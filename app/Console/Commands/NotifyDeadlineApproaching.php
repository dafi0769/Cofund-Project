<?php

namespace App\Console\Commands;

use App\Models\Campaign;
use App\Models\NotificationRecord;
use App\Notifications\CoFundEventEmail;
use Illuminate\Console\Command;

class NotifyDeadlineApproaching extends Command
{
    protected $signature = 'campaign:notify-deadline';

    protected $description = 'Kirim pengingat deadline campaign H-3 dan H-1 kepada backer.';

    public function handle(): int
    {
        $createdCount = 0;

        foreach ([3, 1] as $daysRemaining) {
            $targetDeadline = today()->addDays($daysRemaining);

            Campaign::query()
                ->where('status', 'active')
                ->whereDate('deadline', $targetDeadline)
                ->with(['backings' => fn ($query) => $query
                    ->where('status', 'completed')
                    ->with('user')])
                ->orderBy('id')
                ->chunkById(100, function ($campaigns) use ($daysRemaining, &$createdCount): void {
                    foreach ($campaigns as $campaign) {
                        foreach ($campaign->backings->unique('user_id') as $backing) {
                            $backer = $backing->user;
                            if (! $backer) {
                                continue;
                            }

                            $eventKey = 'deadline-'.$campaign->id.'-'.$daysRemaining;
                            $alreadySent = NotificationRecord::query()
                                ->where('user_id', $backer->id)
                                ->where('type', 'deadline_approaching')
                                ->where('data->event_key', $eventKey)
                                ->exists();

                            if ($alreadySent) {
                                continue;
                            }

                            $title = 'Deadline campaign mendekat';
                            $body = 'Campaign '.$campaign->title.' berakhir dalam '.$daysRemaining.' hari.';

                            NotificationRecord::create([
                                'user_id' => $backer->id,
                                'type' => 'deadline_approaching',
                                'title' => $title,
                                'body' => $body,
                                'data' => [
                                    'event_key' => $eventKey,
                                    'campaign_id' => $campaign->id,
                                    'days_remaining' => $daysRemaining,
                                ],
                            ]);

                            if ($daysRemaining === 1) {
                                $backer->notify(new CoFundEventEmail($title, [$body]));
                            }

                            $createdCount++;
                        }
                    }
                });
        }

        $this->info("Notifikasi deadline dibuat: {$createdCount}.");

        return self::SUCCESS;
    }
}
