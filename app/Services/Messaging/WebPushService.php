<?php

namespace App\Services\Messaging;

use App\Models\ManagerAlert;
use App\Models\ManagerAlertPreference;
use App\Models\PushSubscription;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

class WebPushService
{
    public function quiet(ManagerAlertPreference $prefs): bool
    {
        $start = $prefs->quiet_hours_start ? substr((string) $prefs->quiet_hours_start, 0, 5) : null;
        $end = $prefs->quiet_hours_end ? substr((string) $prefs->quiet_hours_end, 0, 5) : null;
        $t = now()->format('H:i');
        if (! $start || ! $end || $start === $end) {
            return false;
        }

        return $start < $end ? ($t >= $start && $t < $end) : ($t >= $start || $t < $end);
    }

    public function send(PushSubscription $sub, ManagerAlert $alert): int
    {
        $push = new WebPush(['VAPID' => ['subject' => config('manager.subject'), 'publicKey' => config('manager.public_key'), 'privateKey' => config('manager.private_key')]], [], new \GuzzleHttp\Client(['timeout' => 10, 'allow_redirects' => false]));
        $report = $push->sendOneNotification(Subscription::create(['endpoint' => $sub->endpoint, 'publicKey' => $sub->public_key, 'authToken' => $sub->auth_token, 'contentEncoding' => 'aes128gcm']), json_encode(['title' => $alert->title, 'key' => $alert->alert_key, 'url' => $alert->url], JSON_THROW_ON_ERROR));

        return $report->getResponse()?->getStatusCode() ?? 0;
    }
}
