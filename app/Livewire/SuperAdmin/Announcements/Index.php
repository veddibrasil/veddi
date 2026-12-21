<?php

namespace App\Livewire\SuperAdmin\Announcements;

use App\Livewire\SuperAdmin\Concerns\RequiresSuperAdmin;
use App\Models\PlatformAnnouncement;
use Livewire\Component;

class Index extends Component
{
    use RequiresSuperAdmin;

    public function deleteAnnouncement(int $id): void
    {
        PlatformAnnouncement::query()->findOrFail($id)->delete();
        session()->flash('status', 'Novidade removida.');
    }

    public function togglePublish(int $id): void
    {
        $announcement = PlatformAnnouncement::query()->findOrFail($id);
        $announcement->update([
            'published_at' => $announcement->published_at ? null : now(),
        ]);
        session()->flash('status', $announcement->published_at ? 'Novidade publicada.' : 'Novidade movida para rascunho.');
    }

    public function render()
    {
        return view('livewire.super-admin.announcements.index', [
            'announcements' => PlatformAnnouncement::query()
                ->withCount('reads')
                ->latest('published_at')
                ->latest('id')
                ->get(),
        ])->layout('layouts.app', ['title' => 'Novidades da Plataforma']);
    }
}
