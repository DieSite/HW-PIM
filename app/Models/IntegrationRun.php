<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Throwable;

/**
 * One run of a sync with an external system, such as the nightly Brinker
 * stock import, with its outcome and summary.
 */
class IntegrationRun extends Model
{
    public const RUNNING = 'running';

    public const SUCCESS = 'success';

    public const FAILED = 'failed';

    protected $fillable = [
        'system',
        'status',
        'summary',
        'error',
        'started_at',
        'finished_at',
    ];

    public static function start(string $system): self
    {
        return self::query()->create([
            'system'     => $system,
            'status'     => self::RUNNING,
            'started_at' => now(),
        ]);
    }

    /**
     * Run $callback as one recorded run of $system. Its return value, when an
     * array, becomes the summary; an exception marks the run failed and is
     * thrown on.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    public static function track(string $system, callable $callback): mixed
    {
        $run = self::start($system);

        try {
            $result = $callback();
        } catch (Throwable $exception) {
            $run->fail($exception->getMessage());

            throw $exception;
        }

        $run->succeed(is_array($result) ? $result : null);

        return $result;
    }

    /**
     * @param  array<string, mixed>|null  $summary
     */
    public function succeed(?array $summary = null): void
    {
        $this->update(['status' => self::SUCCESS, 'summary' => $summary, 'finished_at' => now()]);
    }

    public function fail(string $error): void
    {
        $this->update(['status' => self::FAILED, 'error' => Str::limit($error, 2000), 'finished_at' => now()]);
    }

    public function durationSeconds(): ?int
    {
        return $this->finished_at ? (int) $this->started_at->diffInSeconds($this->finished_at) : null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'summary'     => 'array',
            'started_at'  => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
