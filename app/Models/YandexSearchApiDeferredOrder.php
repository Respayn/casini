<?php

namespace App\Models;

use App\Enums\YandexSearchApiDeferredOrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $project_id
 * @property int $serp_task_id
 * @property Carbon $check_date
 * @property string $operation_id
 * @property YandexSearchApiDeferredOrderStatus $status
 * @property Carbon $ordered_at
 * @property Carbon|null $completed_at
 * @property string|null $last_error
 */
class YandexSearchApiDeferredOrder extends Model
{
    protected $fillable = [
        'project_id',
        'serp_task_id',
        'check_date',
        'operation_id',
        'status',
        'ordered_at',
        'completed_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'check_date' => 'date',
            'status' => YandexSearchApiDeferredOrderStatus::class,
            'ordered_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(SerpTask::class, 'serp_task_id');
    }
}
