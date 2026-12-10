<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Filament\Admin\Resources\SmsSenderNames\SmsSenderNameResource;
use App\Models\Client;
use App\Models\SmsSenderName;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** To super-admins: a client asked for an SMS sender name. */
class SmsSenderNameRequestedNotification extends Notification
{
    public function __construct(public SmsSenderName $senderName, public Client $client) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Sender name requested: :name (:client)', ['name' => $this->senderName->name, 'client' => $this->client->name]))
            ->greeting(__('A client wants its own SMS sender name.'))
            ->line(__(':client asked for the sender name ":name".', ['client' => $this->client->name, 'name' => $this->senderName->name]))
            ->line(__('Register it in NextSMS (Customer Profile → Sender Names), then mark it in the admin panel.'))
            ->action(__('Open sender names'), SmsSenderNameResource::getUrl('index', panel: 'admin'));
    }
}
