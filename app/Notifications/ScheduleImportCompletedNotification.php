<?php

namespace App\Notifications;

use App\Enums\AppNotificationType;
use App\Models\AcademicYear;
use App\Services\Schedules\ScheduleImportSummary;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ScheduleImportCompletedNotification extends Notification
{
    public function __construct(
        public AcademicYear $year,
        public ScheduleImportSummary $summary,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'broadcast', 'mail'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $label = $this->yearLabel();

        return [
            'type' => AppNotificationType::ScheduleImportCompleted->value,
            'title' => AppNotificationType::ScheduleImportCompleted->label(),
            'message' => "Se aplicó el horario del ciclo {$label}: {$this->summary->created} creados, {$this->summary->skipped} omitidos, {$this->summary->teachersAssigned} maestros asignados.",
            'action_url' => '/school-structure/schedules',
            'entity_type' => 'academic_year',
            'entity_id' => $this->year->id,
            'meta' => $this->summary->toArray(),
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }

    public function toMail(object $notifiable): MailMessage
    {
        $label = $this->yearLabel();
        $unmatchedSubjects = $this->summary->unmatchedSubjects;
        $unmatchedTeachers = $this->summary->unmatchedTeachers;

        $mail = (new MailMessage)
            ->subject("Horarios importados · {$label}")
            ->line("Se aplicó la importación de horarios del ciclo {$label}.")
            ->line("Planeados: {$this->summary->planned}. Creados: {$this->summary->created}. Omitidos: {$this->summary->skipped}. Maestros asignados: {$this->summary->teachersAssigned}.");

        if ($unmatchedSubjects !== []) {
            $mail->line('Materias no reconocidas: '.implode(', ', array_slice($unmatchedSubjects, 0, 25)));
        }
        if ($unmatchedTeachers !== []) {
            $mail->line('Hojas de docente sin coincidencia: '.implode(', ', array_slice($unmatchedTeachers, 0, 25)));
        }

        return $mail->action('Ver horarios', rtrim((string) config('app.frontend_url'), '/').'/school-structure/schedules');
    }

    private function yearLabel(): string
    {
        return trim(($this->year->year_start ?? '').'-'.($this->year->year_end ?? ''))
            ?: (string) $this->year->id;
    }
}
