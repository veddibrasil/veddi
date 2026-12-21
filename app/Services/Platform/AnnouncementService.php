<?php

namespace App\Services\Platform;

use App\Models\Company;
use App\Models\PlatformAnnouncement;
use App\Models\PlatformAnnouncementRead;
use App\Models\User;
use App\Services\Company\AddonModulePricing;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Central de novidades dentro do painel (M-Plat-3, onda 4).
 * Filtra por papel/módulo e renderiza Markdown sanitizado (html_input => strip).
 */
class AnnouncementService
{
    /** @return Collection<int, PlatformAnnouncement> */
    public function visibleFor(User $user, ?Company $company): Collection
    {
        if (! config('platform.announcements_enabled', true)) {
            return collect();
        }

        $role = $company ? $user->roleForCompany($company) : null;
        $enabledModules = $company
            ? array_keys(array_filter(AddonModulePricing::enabledModules($company)))
            : [];

        return PlatformAnnouncement::query()
            ->published()
            ->latest('published_at')
            ->limit(50)
            ->get()
            ->filter(function (PlatformAnnouncement $announcement) use ($role, $enabledModules) {
                $targetRoles = array_values(array_filter((array) $announcement->target_roles));
                if ($targetRoles !== [] && ($role === null || ! in_array($role, $targetRoles, true))) {
                    return false;
                }

                $targetModules = array_values(array_filter((array) $announcement->target_modules));
                if ($targetModules !== [] && array_intersect($targetModules, $enabledModules) === []) {
                    return false;
                }

                return true;
            })
            ->values();
    }

    public function unreadCount(User $user, ?Company $company): int
    {
        $visible = $this->visibleFor($user, $company);
        if ($visible->isEmpty()) {
            return 0;
        }

        $readIds = PlatformAnnouncementRead::query()
            ->where('user_id', $user->id)
            ->whereIn('announcement_id', $visible->pluck('id'))
            ->pluck('announcement_id')
            ->all();

        return $visible->reject(fn (PlatformAnnouncement $a) => in_array($a->id, $readIds, true))->count();
    }

    public function markRead(PlatformAnnouncement $announcement, User $user): void
    {
        PlatformAnnouncementRead::query()->firstOrCreate(
            [
                'announcement_id' => $announcement->id,
                'user_id' => $user->id,
            ],
            [
                'read_at' => now(),
            ]
        );
    }

    /** @param  Collection<int, PlatformAnnouncement>  $announcements */
    public function markAllRead(Collection $announcements, User $user): void
    {
        foreach ($announcements as $announcement) {
            $this->markRead($announcement, $user);
        }
    }

    public static function renderMarkdown(string $markdown): string
    {
        return Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }
}
