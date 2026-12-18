@extends('layouts.duralux')

@section('title', 'CAPA Register | SaaS ERP')
@section('page-title', 'Corrective & Preventive Actions (CAPA)')
@section('breadcrumb', 'CAPA')

@section('content')
    {{-- QU-04: CAPAs are raised only from an NCR ("Raise CAPA" on the NCR page or list). --}}
    <div class="erp-single-panel">
        <p class="text-muted fs-12 mb-3">
            <i class="feather-info me-1"></i>A CAPA is raised from an NCR — open an NCR (or use <strong>Raise CAPA</strong> in the <a href="{{ route('production.ncrs.index') }}">NCR list</a>).
        </p>

        <!-- Toolbar: Sort, Filters -->
        <div class="d-flex align-items-center mb-3">
            <h5 class="fw-bold text-dark mb-0">CAPA Log</h5>
            <div class="d-flex gap-2 ms-auto">
                @php
                    $sortOrder = request('sort_order', 'desc');
                @endphp
                <x-ui.sort-dropdown label="Sort">
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'id', 'sort_order' => 'desc']) }}" class="dropdown-item {{ $sortOrder === 'desc' ? 'active' : '' }}">
                        <span>{{ __('production.sort_newest_first') }}</span>
                    </a>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'id', 'sort_order' => 'asc']) }}" class="dropdown-item {{ $sortOrder === 'asc' ? 'active' : '' }}">
                        <span>{{ __('production.sort_oldest_first') }}</span>
                    </a>
                </x-ui.sort-dropdown>

                <form method="GET" action="{{ route('production.capas.index') }}" class="d-inline">
                    <x-ui.filter label="Filter" offset="0, 5">
                        <h6 class="fw-bold text-dark fs-12 mb-3"><i class="feather-sliders me-1 text-primary"></i>{{ __('production.filter_options') }}</h6>

                        <div class="mb-3">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.search_keywords') }}</label>
                            <x-ui.input name="search" placeholder="Search CAPA number, NCR or action..." value="{{ request('search') }}" />
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.status') }}</label>
                            <x-ui.select name="status" :options="[
                                '' => 'All Statuses',
                                'open' => 'Open / Raised',
                                'filled' => 'Filled (Pending Sign-Off)',
                                'closed' => 'Signed & Completed'
                            ]" selected="{{ request('status') }}" data-select2-selector="default" />
                        </div>

                        <div class="d-flex gap-2 justify-content-end mt-4">
                            <a href="{{ route('production.capas.index') }}" class="btn btn-sm btn-light border">{{ __('production.reset') }}</a>
                            <button type="submit" class="btn btn-sm btn-primary">{{ __('production.apply_filters') }}</button>
                        </div>
                    </x-ui.filter>
                </form>
            </div>
        </div>

        <!-- CAPA Table -->
        <x-ui.odoo-form-ui type="table">
            <thead>
                <tr>
                    <th style="width: 16%">CAPA Number</th>
                    <th style="width: 18%">Linked NCR</th>
                    <th style="width: 18%">Production Order</th>
                    <th style="width: 18%">Raised By</th>
                    <th style="width: 12%">{{ __('production.status') }}</th>
                    <th style="width: 13%">Raised On</th>
                    <th class="text-end" style="width: 5%">{{ __('production.actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($capas as $capa)
                    <tr>
                        <td class="font-monospace fw-bold text-primary">
                            <a href="{{ route('production.capas.show', $capa->id) }}" class="text-primary hover-primary">
                                {{ $capa->capa_number }}
                            </a>
                        </td>
                        <td>
                            @if($capa->ncr)
                                <a href="{{ route('production.ncrs.show', $capa->ncr->id) }}" class="font-monospace fw-semibold text-danger">
                                    {{ $capa->ncr->ncr_number }}
                                </a>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td>
                            @if($capa->ncr?->order)
                                <a href="{{ route('production.orders.show', $capa->ncr->order->id) }}" class="fw-semibold text-primary">
                                    {{ $capa->ncr->order->order_number }}
                                </a>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td class="text-dark fw-medium">{{ $capa->raiser?->name ?? '—' }}</td>
                        <td>
                            @if($capa->isClosed())
                                <span class="erp-badge-active">{{ $capa->statusLabel() }}</span>
                            @elseif($capa->isFilled())
                                <span class="erp-badge-pending">{{ $capa->statusLabel() }}</span>
                            @else
                                <span class="erp-badge-draft">{{ $capa->statusLabel() }}</span>
                            @endif
                        </td>
                        <td class="text-muted text-nowrap">{{ optional($capa->created_at)->format('d/m/Y H:i') ?? '—' }}</td>
                        <td class="text-end">
                            <x-ui.action-dropdown :viewUrl="route('production.capas.show', $capa->id)" />
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="text-center py-4 text-muted">
                            <i class="feather-alert-circle me-2 fs-16"></i>No CAPA records found.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </x-ui.odoo-form-ui>

        <x-ui.pagination :paginator="$capas" />
    </div>
@endsection
