<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionDcsAlarm;
use App\Domains\Production\Models\ProductionDcsReading;
use App\Domains\Production\Models\ProductionDcsTag;
use App\Domains\Production\Models\ProductionDcsTotalizer;
use App\Domains\Production\Models\ProductionOrder;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * DCS / SCADA data (VCI PDF 6.3, 11, S14, PRD-04). Hourly values keyed in by hand, gaps filled by approved substitution, alarms written to the
 * production event log, and the instrument totals checked against what the ERP posted for the run.
 *
 * Rules taken from the PDF:
 *  - the ERP keeps hourly aggregates and totalizer readings, not raw seconds (section 11);
 *  - FT-101 totalizer against the ERP charge must be within 0.5% (6.3); the same limit flags a manual charge entry (S14);
 *  - pitch flow sum against the dip-based receipt: 1.0% (S14);
 *  - a missing hour (quality Bad) is filled by substitution with a reason code and supervisor approval, the daily charge stays unchanged (6.3);
 *  - an alarm is logged to the event log and never changes posted quantities (6.3).
 */
class DcsDataService
{
    public const LIMIT_TOTALIZER_PERCENT = 0.5;
    public const LIMIT_MANUAL_CHARGE_PERCENT = 0.5;
    public const LIMIT_DIP_PERCENT = 1.0;

    public function __construct(private readonly ProductionEventService $events)
    {
    }

    // ── Hourly entry ────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Save one hour of the sheet: one value per tag, one quality for the whole record (as in the PDF table).
     * Quality Bad means the record is missing: the rows are stored with no value so the gap is visible and can be substituted later.
     *
     * @param array<int, float|string|null> $values tag id => value
     * @return array{saved:int, warnings:array<int,string>}
     */
    public function saveHourly(int $tenantId, int $userId, CarbonInterface $hour, ?string $runReference, ?int $orderId, string $quality, array $values, ?string $remarks): array
    {
        if (!in_array($quality, [ProductionDcsReading::QUALITY_GOOD, ProductionDcsReading::QUALITY_BAD], true)) {
            throw new \DomainException('Only Good or Bad can be keyed in. A missing hour is filled later by substitution with a reason and approval.');
        }

        $hour = Carbon::instance($hour)->startOfHour();
        if ($quality === ProductionDcsReading::QUALITY_BAD) {
            // A missing record covers every tag of the hourly sheet, whatever was typed.
            $values = ProductionDcsTag::where('tenant_id', $tenantId)->where('is_active', true)->where('in_hourly_sheet', true)
                ->pluck('id')->mapWithKeys(fn ($id) => [$id => null])->all();
        }
        $tags = ProductionDcsTag::where('tenant_id', $tenantId)->where('is_active', true)->whereIn('id', array_keys($values))->get()->keyBy('id');
        $warnings = [];
        $saved = 0;

        DB::transaction(function () use ($tenantId, $userId, $hour, $runReference, $orderId, $quality, $values, $remarks, $tags, &$warnings, &$saved) {
            foreach ($values as $tagId => $raw) {
                $tag = $tags->get((int) $tagId);
                if (!$tag) {
                    continue;
                }
                $isBlank = $raw === null || trim((string) $raw) === '';
                if ($quality === ProductionDcsReading::QUALITY_GOOD && $isBlank) {
                    continue; // nothing keyed for this tag
                }
                if ($quality === ProductionDcsReading::QUALITY_GOOD && !is_numeric($raw)) {
                    throw new \DomainException("{$tag->code}: the value must be a number.");
                }

                $exists = ProductionDcsReading::where('tenant_id', $tenantId)->where('tag_id', $tag->id)->where('reading_at', $hour)->exists();
                if ($exists) {
                    throw new \DomainException("{$tag->code} already has a reading for {$hour->format('d M Y H:i')}. Hourly records cannot be overwritten.");
                }

                $value = $quality === ProductionDcsReading::QUALITY_GOOD ? round((float) $raw, 4) : null;
                ProductionDcsReading::create([
                    'tenant_id'           => $tenantId,
                    'tag_id'              => $tag->id,
                    'production_order_id' => $orderId,
                    'run_reference'       => $runReference,
                    'reading_at'          => $hour,
                    'value'               => $value,
                    'quality'             => $quality,
                    'source'              => 'manual',
                    'remarks'             => $remarks,
                    'entered_by'          => $userId,
                ]);
                $saved++;

                if ($value !== null) {
                    if ($tag->alarm_high !== null && $value > $tag->alarm_high) {
                        $warnings[] = "{$tag->code} {$value} {$tag->unit} is above its alarm limit {$tag->alarm_high}. If the DCS raised an alarm, log it on the Alarms page.";
                    } elseif ($tag->alarm_low !== null && $value < $tag->alarm_low) {
                        $warnings[] = "{$tag->code} {$value} {$tag->unit} is below its alarm limit {$tag->alarm_low}. If the DCS raised an alarm, log it on the Alarms page.";
                    } elseif ($tag->isOutsideNormal($value)) {
                        $warnings[] = "{$tag->code} {$value} {$tag->unit} is outside the normal band.";
                    }
                }
            }
        });

        if ($saved === 0) {
            throw new \DomainException('Enter at least one value, or choose quality Bad to record a missing hour.');
        }

        return ['saved' => $saved, 'warnings' => $warnings];
    }

    // ── Gaps and substitution ────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Fill missing or Bad hours of one tag between two hours (inclusive) with a substituted value. Needs a reason code; the rows wait for
     * supervisor approval and are not counted in the DCS totals until approved.
     *
     * @return int number of hours substituted
     */
    public function substitute(int $tenantId, int $userId, int $tagId, CarbonInterface $from, CarbonInterface $to, float $value, string $reasonCode, ?string $remarks, ?string $runReference, ?int $orderId): int
    {
        if (!array_key_exists($reasonCode, ProductionDcsReading::REASON_CODES)) {
            throw new \DomainException('Choose a reason code for the substitution.');
        }
        $tag = ProductionDcsTag::where('tenant_id', $tenantId)->findOrFail($tagId);
        $from = Carbon::instance($from)->startOfHour();
        $to = Carbon::instance($to)->startOfHour();
        if ($to->lt($from)) {
            throw new \DomainException('The end hour is before the start hour.');
        }
        if ($from->diffInHours($to) > 72) {
            throw new \DomainException('Substitute at most 72 hours at a time.');
        }

        $count = 0;
        DB::transaction(function () use ($tenantId, $userId, $tag, $from, $to, $value, $reasonCode, $remarks, $runReference, $orderId, &$count) {
            for ($h = $from->copy(); $h->lte($to); $h->addHour()) {
                $row = ProductionDcsReading::where('tenant_id', $tenantId)->where('tag_id', $tag->id)->where('reading_at', $h)->first();
                if ($row && $row->quality !== ProductionDcsReading::QUALITY_BAD) {
                    continue; // only a missing or Bad hour can be substituted
                }
                $payload = [
                    'value'            => $value,
                    'quality'          => ProductionDcsReading::QUALITY_SUBSTITUTED,
                    'source'           => 'substituted',
                    'original_quality' => ProductionDcsReading::QUALITY_BAD,
                    'reason_code'      => $reasonCode,
                    'remarks'          => $remarks,
                    'entered_by'       => $userId,
                    'approved_by'      => null,
                    'approved_at'      => null,
                ];
                if ($row) {
                    $row->update($payload);
                } else {
                    ProductionDcsReading::create($payload + [
                        'tenant_id' => $tenantId, 'tag_id' => $tag->id, 'reading_at' => $h->copy(),
                        'run_reference' => $runReference, 'production_order_id' => $orderId,
                    ]);
                }
                $count++;
            }
        });

        if ($count === 0) {
            throw new \DomainException('No missing or Bad hour was found in that range.');
        }

        return $count;
    }

    /** Supervisor approval of substituted rows. Also writes the event log entry. @return int rows approved */
    public function approveSubstitutions(int $tenantId, int $userId, array $readingIds): int
    {
        $rows = ProductionDcsReading::with('tag')->where('tenant_id', $tenantId)->whereIn('id', $readingIds)
            ->where('quality', ProductionDcsReading::QUALITY_SUBSTITUTED)->whereNull('approved_at')->get();

        DB::transaction(function () use ($rows, $userId, $tenantId) {
            foreach ($rows as $r) {
                $r->update(['approved_by' => $userId, 'approved_at' => now()]);
            }
            foreach ($rows->groupBy('tag_id') as $group) {
                $first = $group->sortBy('reading_at')->first();
                $last = $group->sortBy('reading_at')->last();
                $tag = $first->tag;
                $this->events->writeEvent($tenantId, [
                    'production_order_id' => $first->production_order_id,
                    'machine_id'          => $tag?->machine_id,
                    'event_type'          => 'dcs_substitution_approved',
                    'title'               => "{$tag?->code} data gap substituted",
                    'description'         => "{$group->count()} hour(s) from {$first->reading_at->format('d M H:i')} to {$last->reading_at->format('d M H:i')} filled by substitution (reason {$first->reason_code}) and approved.",
                    'severity'            => 'info',
                    'event_source'        => 'DCS',
                    'event_time'          => now(),
                    'triggered_by'        => $userId,
                    'metadata'            => ['tag' => $tag?->code, 'hours' => $group->count(), 'reason_code' => $first->reason_code, 'value' => $first->value],
                ]);
            }
        });

        return $rows->count();
    }

    // ── Alarms ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function logAlarm(int $tenantId, int $userId, int $tagId, CarbonInterface $at, int $durationMinutes, string $type, float $value, ?float $limit, string $severity, ?string $runReference, ?int $orderId, ?string $remarks): ProductionDcsAlarm
    {
        $tag = ProductionDcsTag::where('tenant_id', $tenantId)->findOrFail($tagId);
        $limit ??= $type === 'low' ? $tag->alarm_low : $tag->alarm_high;

        return DB::transaction(function () use ($tenantId, $userId, $tag, $at, $durationMinutes, $type, $value, $limit, $severity, $runReference, $orderId, $remarks) {
            $event = $this->events->writeEvent($tenantId, [
                'production_order_id' => $orderId,
                'machine_id'          => $tag->machine_id,
                'event_type'          => 'dcs_alarm',
                'title'               => "{$tag->code} {$type} alarm {$value} {$tag->unit}",
                'description'         => "{$tag->name}: {$type} alarm at {$value} {$tag->unit} for {$durationMinutes} minute(s)"
                    . ($limit !== null ? " (limit {$limit})" : '') . '. No effect on posted quantities.',
                'severity'            => $severity === 'info' ? 'info' : ($severity === 'critical' ? 'critical' : 'warning'),
                'event_source'        => 'DCS',
                'event_time'          => $at,
                'triggered_by'        => $userId,
                'metadata'            => ['tag' => $tag->code, 'value' => $value, 'limit' => $limit, 'duration_minutes' => $durationMinutes, 'run_reference' => $runReference, 'effect_on_posting' => 'none'],
            ]);

            return ProductionDcsAlarm::create([
                'tenant_id' => $tenantId, 'tag_id' => $tag->id, 'production_order_id' => $orderId, 'run_reference' => $runReference,
                'alarm_at' => $at, 'duration_minutes' => $durationMinutes, 'alarm_type' => $type, 'value' => $value, 'limit_value' => $limit,
                'severity' => $severity, 'remarks' => $remarks, 'event_timeline_id' => $event->id, 'entered_by' => $userId,
            ]);
        });
    }

    // ── Totalizer ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function saveTotalizer(int $tenantId, int $userId, int $tagId, CarbonInterface $at, float $value, ?string $runReference, ?string $remarks): ProductionDcsTotalizer
    {
        $tag = ProductionDcsTag::where('tenant_id', $tenantId)->findOrFail($tagId);
        if (!$tag->is_flow) {
            throw new \DomainException("{$tag->code} is not a flow meter, it has no totalizer.");
        }
        $dup = ProductionDcsTotalizer::where('tenant_id', $tenantId)->where('tag_id', $tag->id)->where('reading_at', $at)->exists();
        if ($dup) {
            throw new \DomainException("{$tag->code} already has a totalizer reading at that time.");
        }

        return ProductionDcsTotalizer::create([
            'tenant_id' => $tenantId, 'tag_id' => $tag->id, 'run_reference' => $runReference, 'reading_at' => $at, 'value' => $value,
            'remarks' => $remarks, 'entered_by' => $userId,
        ]);
    }

    // ── Reports ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Run references that have DCS data, newest first. @return Collection<int,string> */
    public function runReferences(int $tenantId): Collection
    {
        return collect()
            ->merge(ProductionDcsReading::where('tenant_id', $tenantId)->whereNotNull('run_reference')->distinct()->pluck('run_reference'))
            ->merge(ProductionDcsAlarm::where('tenant_id', $tenantId)->whereNotNull('run_reference')->distinct()->pluck('run_reference'))
            ->merge(ProductionDcsTotalizer::where('tenant_id', $tenantId)->whereNotNull('run_reference')->distinct()->pluck('run_reference'))
            ->unique()->sortDesc()->values();
    }

    /**
     * Hours that need attention: Bad hours (value missing) and substituted hours waiting for the supervisor.
     *
     * @return array{bad:Collection, pending:Collection}
     */
    public function openItems(int $tenantId, ?string $runReference): array
    {
        $base = fn () => ProductionDcsReading::with('tag')->where('tenant_id', $tenantId)
            ->when($runReference, fn ($q) => $q->where('run_reference', $runReference))->orderBy('reading_at');

        return [
            'bad'     => $base()->where('quality', ProductionDcsReading::QUALITY_BAD)->get(),
            'pending' => $base()->where('quality', ProductionDcsReading::QUALITY_SUBSTITUTED)->whereNull('approved_at')->get(),
        ];
    }

    /** Date range (first and last day) of the readings of a run, for default filters. @return array{0:?string,1:?string} */
    public function runWindow(int $tenantId, ?string $runReference): array
    {
        $q = ProductionDcsReading::where('tenant_id', $tenantId);
        if ($runReference) {
            $q->where('run_reference', $runReference);
        }
        $min = $q->min('reading_at');
        $max = (clone $q)->max('reading_at');

        return [$min ? Carbon::parse($min)->toDateString() : null, $max ? Carbon::parse($max)->toDateString() : null];
    }

    /**
     * The hourly sheet of one day: 24 rows, one cell per sheet tag, as in the PDF 6.3 table.
     *
     * @return array{tags:Collection, rows:array<int,array>, totals:array<int,array>}
     */
    public function hourlyGrid(int $tenantId, ?string $runReference, string $date): array
    {
        $tags = ProductionDcsTag::where('tenant_id', $tenantId)->where('is_active', true)->where('in_hourly_sheet', true)->orderBy('sort_order')->orderBy('code')->get();
        $day = Carbon::parse($date)->startOfDay();

        $readings = ProductionDcsReading::where('tenant_id', $tenantId)
            ->whereIn('tag_id', $tags->pluck('id'))
            ->whereBetween('reading_at', [$day, $day->copy()->endOfDay()])
            ->when($runReference, fn ($q) => $q->where(function ($w) use ($runReference) {
                $w->where('run_reference', $runReference)->orWhereNull('run_reference');
            }))
            ->get()->groupBy(fn ($r) => $r->reading_at->format('H'));

        $rows = [];
        $sums = [];
        $counts = [];
        for ($h = 0; $h < 24; $h++) {
            $key = str_pad((string) $h, 2, '0', STR_PAD_LEFT);
            $hourRows = ($readings->get($key) ?? collect())->keyBy('tag_id');
            $cells = [];
            $worst = null;
            foreach ($tags as $tag) {
                $r = $hourRows->get($tag->id);
                $cells[$tag->id] = $r;
                if ($r) {
                    $worst = $this->worseQuality($worst, $r);
                    if ($r->countsInTotals()) {
                        $sums[$tag->id] = ($sums[$tag->id] ?? 0) + $r->value;
                        $counts[$tag->id] = ($counts[$tag->id] ?? 0) + 1;
                    }
                }
            }
            $rows[$h] = ['hour' => $key . ':00', 'cells' => $cells, 'quality' => $worst, 'recorded' => $hourRows->isNotEmpty()];
        }

        $totals = [];
        foreach ($tags as $tag) {
            $totals[$tag->id] = [
                'sum'   => $sums[$tag->id] ?? null,
                'avg'   => isset($counts[$tag->id]) ? $sums[$tag->id] / $counts[$tag->id] : null,
                'count' => $counts[$tag->id] ?? 0,
            ];
        }

        return ['tags' => $tags, 'rows' => $rows, 'totals' => $totals];
    }

    /** Quality text of an hour: bad beats pending substitution beats approved substitution beats good. */
    private function worseQuality(?string $current, ProductionDcsReading $r): string
    {
        $rank = ['good' => 0, 'substituted' => 1, 'pending' => 2, 'bad' => 3];
        $q = $r->quality === ProductionDcsReading::QUALITY_SUBSTITUTED ? ($r->approved_at ? 'substituted' : 'pending') : $r->quality;

        return ($current !== null && $rank[$current] >= $rank[$q]) ? $current : $q;
    }

    /**
     * Daily summary of a run: per day and tag, the sum (flows, MT) or average (temperature, pressure) of the hours that count, the number of
     * recorded hours and the gap hours. @return array{dates:array, tags:Collection, cells:array}
     */
    public function dailySummary(int $tenantId, ?string $runReference, string $from, string $to): array
    {
        $tags = ProductionDcsTag::where('tenant_id', $tenantId)->where('is_active', true)->where('in_hourly_sheet', true)->orderBy('sort_order')->orderBy('code')->get();
        $start = Carbon::parse($from)->startOfDay();
        $end = Carbon::parse($to)->endOfDay();

        $readings = ProductionDcsReading::where('tenant_id', $tenantId)->whereIn('tag_id', $tags->pluck('id'))
            ->whereBetween('reading_at', [$start, $end])
            ->when($runReference, fn ($q) => $q->where('run_reference', $runReference))
            ->get();

        $cells = [];
        foreach ($readings->groupBy(fn ($r) => $r->reading_at->toDateString()) as $date => $dayRows) {
            foreach ($dayRows->groupBy('tag_id') as $tagId => $rows) {
                $tag = $tags->firstWhere('id', $tagId);
                $counting = $rows->filter->countsInTotals();
                $sum = $counting->sum(fn ($r) => $r->value * ($tag ? $tag->factorOn($r->reading_at) : 1));
                $cells[$date][$tagId] = [
                    'value'       => $counting->isEmpty() ? null : ($tag && $tag->is_flow ? $sum : $sum / $counting->count()),
                    'hours'       => $rows->count(),
                    'gap'         => $rows->filter(fn ($r) => $r->quality === 'bad' || $r->original_quality === 'bad')->count(),
                    'substituted' => $rows->where('quality', 'substituted')->count(),
                    'pending'     => $rows->filter->isPendingApproval()->count(),
                    'min'         => $counting->min('value'),
                    'max'         => $counting->max('value'),
                ];
            }
        }
        ksort($cells);

        return ['dates' => array_keys($cells), 'tags' => $tags, 'cells' => $cells];
    }

    /**
     * PRD-04: DCS total against what the ERP posted for the run, with data quality and gap hours. One row per flow meter tag; the other
     * tags (temperature, pressure) show their average, minimum and maximum without a variance.
     *
     * @return array<int, array<string,mixed>>
     */
    public function reconcile(int $tenantId, ?string $runReference, string $from, string $to, ?int $tagId = null): array
    {
        $start = Carbon::parse($from)->startOfDay();
        $end = Carbon::parse($to)->endOfDay();
        $tags = ProductionDcsTag::where('tenant_id', $tenantId)->where('is_active', true)
            ->when($tagId, fn ($q) => $q->where('id', $tagId))->orderBy('sort_order')->orderBy('code')->get();

        $orderIds = $this->runOrderIds($tenantId, $runReference);
        $rows = [];

        foreach ($tags as $tag) {
            $readings = ProductionDcsReading::where('tenant_id', $tenantId)->where('tag_id', $tag->id)
                ->when($runReference, fn ($q) => $q->where('run_reference', $runReference))
                ->whereBetween('reading_at', [$start, $end])->orderBy('reading_at')->get();
            $totalizers = ProductionDcsTotalizer::where('tenant_id', $tenantId)->where('tag_id', $tag->id)
                ->when($runReference, fn ($q) => $q->where('run_reference', $runReference))
                ->whereBetween('reading_at', [$start, $end->copy()->addDay()->startOfDay()])->orderBy('reading_at')->get();

            if ($readings->isEmpty() && $totalizers->isEmpty()) {
                continue;
            }

            $counting = $readings->filter->countsInTotals();
            $gapHours = $this->gapHours($readings, $start, $end);
            $substituted = $readings->where('quality', 'substituted');
            $pending = $readings->filter->isPendingApproval()->count();

            $quality = 'Good';
            if ($gapHours['open'] > 0) {
                $quality = "Bad {$gapHours['open']} h";
            } elseif ($substituted->isNotEmpty()) {
                $codes = $substituted->pluck('reason_code')->filter()->unique()->implode(', ');
                $quality = $pending > 0 ? "Substituted {$substituted->count()} h, approval pending" : "Substituted {$substituted->count()} h ({$codes}), approved";
            }

            $row = [
                'tag' => $tag, 'is_flow' => $tag->is_flow, 'hours' => $readings->count(), 'quality' => $quality, 'gap_hours' => $gapHours['total'],
                'gap_open' => $gapHours['open'], 'dcs_total' => null, 'hourly_sum' => null, 'basis' => null, 'erp_posted' => null,
                'variance_pct' => null, 'within_limit' => null, 'limit' => null, 'note' => [], 'avg' => null, 'min' => null, 'max' => null,
                'totalizer_start' => null, 'totalizer_end' => null,
            ];

            if (!$tag->is_flow) {
                $row['avg'] = $counting->isEmpty() ? null : $counting->avg('value');
                $row['min'] = $counting->min('value');
                $row['max'] = $counting->max('value');
                $outside = $counting->filter(fn ($r) => $tag->isOutsideNormal($r->value))->count();
                if ($outside > 0) {
                    $row['note'][] = "{$outside} hour(s) outside the normal band";
                }
                $rows[] = $row;
                continue;
            }

            $hourlySum = $counting->sum(fn ($r) => $r->value * $tag->factorOn($r->reading_at));
            $row['hourly_sum'] = $counting->isEmpty() ? null : round($hourlySum, 4);

            if ($totalizers->count() >= 2) {
                $first = $totalizers->first();
                $last = $totalizers->last();
                $row['dcs_total'] = round(($last->value - $first->value) * $tag->factorOn($first->reading_at), 4);
                $row['basis'] = 'Totalizer';
                $row['totalizer_start'] = $first;
                $row['totalizer_end'] = $last;
            } else {
                $row['dcs_total'] = $row['hourly_sum'];
                $row['basis'] = 'Hourly sum';
            }

            $row['erp_posted'] = $this->erpPosted($tenantId, $tag, $orderIds, $start, $end);
            if ($row['erp_posted'] === null) {
                $row['note'][] = 'No ERP posting found for this run yet';
            } elseif ((float) $row['erp_posted'] > 0 && $row['dcs_total'] !== null) {
                $row['variance_pct'] = $this->variancePercent($row['dcs_total'], $row['erp_posted']);
                $row['limit'] = self::LIMIT_TOTALIZER_PERCENT;
                $row['within_limit'] = abs($row['variance_pct']) <= $row['limit'];
            }
            if ($tag->correction_effective_from && (float) $tag->correction_factor !== 1.0) {
                $row['note'][] = "Calibration factor {$tag->correction_factor} applies from {$tag->correction_effective_from->format('d M Y')}";
            }
            if ($gapHours['total'] > 0) {
                $row['note'][] = "{$gapHours['total']} gap hour(s) in the record; the daily charge is unchanged";
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Gap hours of a tag: hours with quality Bad or no record at all inside the span the tag was recorded, plus hours that were Bad and then
     * substituted. 'open' = still unfilled or waiting for approval.
     *
     * @return array{total:int, open:int}
     */
    private function gapHours(Collection $readings, CarbonInterface $start, CarbonInterface $end): array
    {
        if ($readings->isEmpty()) {
            return ['total' => 0, 'open' => 0];
        }
        $first = $readings->first()->reading_at->copy()->startOfHour();
        $last = $readings->last()->reading_at->copy()->startOfHour();
        $byHour = $readings->keyBy(fn ($r) => $r->reading_at->format('Y-m-d H'));

        $total = 0;
        $open = 0;
        for ($h = $first->copy(); $h->lte($last); $h->addHour()) {
            $r = $byHour->get($h->format('Y-m-d H'));
            if ($r === null || $r->quality === 'bad') {
                $total++;
                $open++;
            } elseif ($r->original_quality === 'bad') {
                $total++;
                if ($r->approved_at === null) {
                    $open++;
                }
            }
        }

        return ['total' => $total, 'open' => $open];
    }

    /** ERP side: tar issued to the run's orders (feed meter) or finished goods received (product meter). Null when nothing is posted. */
    private function erpPosted(int $tenantId, ProductionDcsTag $tag, array $orderIds, CarbonInterface $start, CarbonInterface $end): ?float
    {
        if (empty($orderIds)) {
            return null;
        }
        if ($tag->parameter === 'feed_flow') {
            $q = DB::table('production_order_issues')->where('tenant_id', $tenantId)->whereIn('production_order_id', $orderIds)
                ->whereBetween('issued_at', [$start, $end->copy()->addDay()->startOfDay()]);
            if ($tag->product_id) {
                $q->where('product_id', $tag->product_id);
            }
            $sum = $q->sum('quantity_issued');
        } elseif ($tag->parameter === 'product_flow' && $tag->product_id) {
            $sum = DB::table('production_order_receipts')->where('tenant_id', $tenantId)->whereIn('production_order_id', $orderIds)
                ->where('product_id', $tag->product_id)
                ->whereBetween('received_at', [$start, $end->copy()->addDay()->startOfDay()])->sum('quantity_received');
        } else {
            return null;
        }

        return (float) $sum > 0 ? round((float) $sum, 4) : null;
    }

    /** Production orders that belong to a run: the order whose number is the run reference plus every order the readings were linked to. */
    private function runOrderIds(int $tenantId, ?string $runReference): array
    {
        if (!$runReference) {
            return [];
        }
        $ids = ProductionOrder::where('tenant_id', $tenantId)->where('order_number', $runReference)->pluck('id')->all();
        foreach ([ProductionDcsReading::class, ProductionDcsAlarm::class] as $model) {
            $ids = array_merge($ids, $model::where('tenant_id', $tenantId)->where('run_reference', $runReference)->whereNotNull('production_order_id')->distinct()->pluck('production_order_id')->all());
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    // ── Quick checks (S14) ──────────────────────────────────────────────────────────────────────────────────────────────

    /** (measured - reference) / reference, in percent, signed, 4 decimals. */
    public function variancePercent(float $measured, float $reference): ?float
    {
        return $reference == 0.0 ? null : round(($measured - $reference) / $reference * 100, 4);
    }

    /**
     * The S14 checks: a manual charge against the FT-101 delivery (0.5%) and the pitch flow sum against the dip-based receipt (1.0%).
     *
     * @return array{variance_pct:?float, limit:float, status:string, message:string}
     */
    public function quickCheck(string $type, float $measured, float $reference): array
    {
        $limit = $type === 'dip' ? self::LIMIT_DIP_PERCENT : self::LIMIT_MANUAL_CHARGE_PERCENT;
        $pct = $this->variancePercent($measured, $reference);
        if ($pct === null) {
            return ['variance_pct' => null, 'limit' => $limit, 'status' => 'invalid', 'message' => 'The reference quantity cannot be zero.'];
        }
        $ok = abs($pct) <= $limit;
        $message = $ok
            ? "Variance {$pct}% is inside the {$limit}% limit. Passes."
            : "Variance {$pct}% exceeds the {$limit}% limit. Needs approval with a reason before it is posted.";

        return ['variance_pct' => $pct, 'limit' => $limit, 'status' => $ok ? 'pass' : 'needs_approval', 'message' => $message];
    }
}
