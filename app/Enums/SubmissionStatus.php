<?php

namespace App\Enums;

enum SubmissionStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Passed = 'passed';
    case Failed = 'failed';
    case Error = 'error';

    /**
     * The status as shown to the student.
     */
    public function label(): string
    {
        return match ($this) {
            self::Queued => __('Queued'),
            self::Running => __('Running'),
            self::Passed => __('Passed'),
            self::Failed => __('Failed'),
            self::Error => __('Error'),
        };
    }

    /**
     * Colours of the status badge (design-system tokens).
     */
    public function badgeClasses(): string
    {
        return match ($this) {
            self::Queued => 'bg-canvas text-muted',
            self::Running => 'bg-sky text-sky-ink',
            self::Passed => 'bg-soft text-success',
            self::Failed => 'bg-error-soft text-error',
            self::Error => 'bg-warning-soft text-warning',
        };
    }
}
