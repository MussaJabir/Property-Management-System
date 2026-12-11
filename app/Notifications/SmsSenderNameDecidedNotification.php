<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\SmsSenderName;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** To the client's owner: their sender name was approved or rejected. */
class SmsSenderNameDecidedNotification extends Notification
{
    public function __construct(public SmsSenderName $senderName) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'type' => 'sms_sender_name_decided',
            'name' => $this->senderName->name,
            'status' => $this->senderName->status,
            'reason' => $this->senderName->rejection_reason,
            'url' => url('/manage/sms'),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $approved = $this->senderName->status === SmsSenderName::STATUS_APPROVED;
        $mail = (new MailMessage)
            ->subject($approved
                ? __('Your SMS sender name ":name" is approved', ['name' => $this->senderName->name])
                : __('Your SMS sender name ":name" was not approved', ['name' => $this->senderName->name]))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name ?? '']));

        if ($approved) {
            return $mail
                ->line(__('Your SMS now go out under ":name".', ['name' => $this->senderName->name]))
                ->action(__('Open SMS'), url('/manage/sms'));
        }

        return $mail
            ->line(__('Reason: :reason', ['reason' => $this->senderName->rejection_reason ?? '—']))
            ->line(__('You can ask for a different name.'))
            ->action(__('Ask for another name'), url('/manage/sms'));
    }
}
