<?php

namespace App\Livewire\Admin\Announcements;

use App\Models\PlatformAnnouncement;
use App\Models\PlatformAnnouncementRead;
use App\Services\Platform\AnnouncementService;
use Livewire\Component;

class Index extends Component
{
    public function mount(): void
    {
        abort_unless(config('platform.announcements_enabled', true), 404);
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;
        $role = $company ? $user?->roleForCompany($company) : null;
        $allowedRoles = ['company_admin', 'branch_manager', 'cozinha', 'caixa', 'bar', 'entrega', 'garcom', 'contador'];
        abort_unless($user && ($user->isSuperAdmin() || in_array($role, $allowedRoles, true)), 403);
    }

    public function markRead(int $announcementId, AnnouncementService $service): void
    {
        $announcement = PlatformAnnouncement::query()->published()->findOrFail($announcementId);
        $service->markRead($announcement, auth()->user());
    }

    public function markAllRead(AnnouncementService $service): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $visible = $service->visibleFor(auth()->user(), $company);
        $service->markAllRead($visible, auth()->user());
        session()->flash('status', 'Todas as novidades marcadas como lidas.');
    }

    public function render(AnnouncementService $service)
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $announcements = $service->visibleFor(auth()->user(), $company);
        $readIds = PlatformAnnouncementRead::query()
            ->where('user_id', auth()->id())
            ->whereIn('announcement_id', $announcements->pluck('id'))
            ->pluck('announcement_id')
            ->all();

        return view('livewire.admin.announcements.index', [
            'announcements' => $announcements,
            'readIds' => $readIds,
        ])->layout('layouts.app', ['title' => 'Novidades']);
    }
}
