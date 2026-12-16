<?php

namespace App\Models;

use App\Services\ExternalSystems\ExternalRequestRecorder;
use Illuminate\Database\Eloquent\Model;

/**
 * The calls to one external system in one hour.
 *
 * @see ExternalRequestRecorder
 */
class ExternalRequestStat extends Model
{
    protected $fillable = [
        'system',
        'hour',
        'requests',
        'failures',
        'total_ms',
        'max_ms',
        'last_status',
        'last_error',
        'last_error_at',
        'last_success_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hour'            => 'datetime',
            'requests'        => 'integer',
            'failures'        => 'integer',
            'total_ms'        => 'integer',
            'max_ms'          => 'integer',
            'last_status'     => 'integer',
            'last_error_at'   => 'datetime',
            'last_success_at' => 'datetime',
        ];
    }
}
