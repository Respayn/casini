<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $project_id
 * @property string $report
 * @property Carbon $period_from
 * @property Carbon $period_to
 * @property int $value
 */
class YandexMetrikaVisitsPeriodTotal extends Model
{
    protected $table = 'yandex_metrika_visits_period_totals';

    protected $fillable = [
        'project_id',
        'report',
        'period_from',
        'period_to',
        'value',
    ];

    protected $casts = [
        'period_from' => 'date',
        'period_to' => 'date',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
