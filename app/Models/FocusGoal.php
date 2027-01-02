<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FocusGoal extends Model
{
    public const PERIODS = ['day' => 1, 'week' => 7];

    protected $fillable = ['user_id', 'period', 'minutes', 'label', 'channel_id', 'starts_at', 'ends_at', 'reached_at'];

    protected $casts = [
        'minutes' => 'integer',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'reached_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Minutes focused since the goal was set, wherever.
     */
    public function progress(): int
    {
        return (int) FocusedSession::where('user_id', $this->user_id)
            ->where('started_at', '>=', $this->starts_at)
            ->where('started_at', '<', $this->ends_at)
            ->sum('minute_focused');
    }

    public function isOpen(): bool
    {
        return $this->ends_at->isFuture();
    }

    /** 4h, 1h30, 45min. */
    public static function duration(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;
        if ($hours === 0) {
            return "{$rest}min";
        }

        return $rest ? sprintf('%dh%02d', $hours, $rest) : "{$hours}h";
    }

    /** today / this week */
    public function periodText(): string
    {
        return $this->period === 'week' ? 'this week' : 'today';
    }

    public function about(): string
    {
        return $this->label ? " on **{$this->label}**" : '';
    }
}
