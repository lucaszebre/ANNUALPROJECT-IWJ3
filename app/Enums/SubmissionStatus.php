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
            self::Queued => 'En attente',
            self::Running => 'En cours',
            self::Passed => 'Réussi',
            self::Failed => 'Échoué',
            self::Error => 'Erreur',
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
