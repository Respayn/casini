<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $project_id
 * @property string $search_engine
 * @property Carbon $month
 * @property string $grain
 * @property int $visits
 * @property int $conversions
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Project $project
 */
class YandexMetrikaSearchEnginesStats extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'search_engine',
        'month',
        'grain',
        'visits',
        'conversions',
        'visits_collected',
        'conversions_collected',
    ];

    protected $casts = [
        'month' => 'date',
    ];

    /**
     * Проект, к которому относится статистика.
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
