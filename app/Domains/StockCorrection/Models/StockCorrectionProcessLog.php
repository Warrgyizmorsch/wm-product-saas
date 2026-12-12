<?php

namespace App\Domains\StockCorrection\Models;

use App\Core\Database\BaseModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** P2-04 — one line of the one-time process log kept on the correction screen (start, notes, finish). */
class StockCorrectionProcessLog extends BaseModel
{
    protected $table = 'stock_correction_process_logs';

    protected $fillable = ['tenant_id', 'stock_correction_id', 'event', 'entry', 'quantity', 'user_id', 'logged_at'];

    protected $casts = ['quantity' => 'float', 'logged_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
