<?php

namespace App\Services;

use App\Models\NotificationRecord;
use App\Models\User;
use App\Notifications\CoFundEventEmail;

class CampaignNotificationService
{
    public function sendOnce(
        User $user,
        string $type,
        string $eventKey,
        string $title,
        string $body,
        array $data = [],
    ): void {
        $notification = NotificationRecord::query()
            ->where('user_id', $user->id)
            ->where('type', $type)
            ->where('data->event_key', $eventKey)
            ->first();

        if (! $notification) {
            $notification = NotificationRecord::create([
                'user_id' => $user->id,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'data' => array_merge($data, ['event_key' => $eventKey]),
            ]);
        }

        if (! data_get($notification->data, 'email_queued', false)) {
            $user->notify(new CoFundEventEmail($title, [$body]));
            $notification->update([
                'data' => array_merge($notification->data ?? [], ['email_queued' => true]),
            ]);
        }
    }
}
