<?php

namespace App\Notifications;

use App\Models\AnalyticsAlert;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * A critical alert backed by real data: a critical cross-platform insight or a critical
 * metric anomaly. Sent by TeamNotifier, which decides whether an alert qualifies.
 */
class CriticalAlertTriggered extends TeamNotification
{
    public function __construct(public readonly AnalyticsAlert $alert) {}

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Critical alert: {$this->alert->title}")
            ->line($this->excerpt($this->alert->description))
            // EA-8 (E-02): the link switches to the company the alert is about (a person may belong to several), and the mail names it.
            ->action('View in Dot.Analytics', route('notifications.team', ['team' => $this->alert->team_id]))
            ->line('You are receiving this because you are a member of '.(data_get($this->alert, 'team.name') ?? 'the company').', which this critical alert was raised for.')
            ->line('To stop these emails, switch off critical-alert email in your preferences: '.route('me.preferences'));
    }

    protected function payload(): array
    {
        return [
            'type' => 'critical_alert',
            'title' => $this->alert->title,
            'description' => $this->excerpt($this->alert->description),
            'url' => route('notifications.team', ['team' => $this->alert->team_id]),
            'team_id' => $this->alert->team_id,
        ];
    }

    protected function mailPreference(): ?string
    {
        return 'mail_alerts';
    }
}
