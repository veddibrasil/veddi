<?php

namespace App\Livewire\SuperAdmin\Announcements;

use App\Livewire\SuperAdmin\Concerns\RequiresSuperAdmin;
use App\Models\PlatformAnnouncement;
use App\Services\Company\AddonModulePricing;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;

class Form extends Component
{
    use RequiresSuperAdmin;

    public const ROLE_OPTIONS = [
        'company_admin' => 'Administrador',
        'branch_manager' => 'Gerente',
        'caixa' => 'Caixa',
        'cozinha' => 'Cozinha',
        'bar' => 'Bar',
        'garcom' => 'Garçom',
        'entrega' => 'Entrega',
        'contador' => 'Contador',
    ];

    public ?PlatformAnnouncement $announcement = null;

    public string $title = '';

    public string $summary = '';

    public string $body_markdown = '';

    public string $category = 'feature';

    public string $help_url = '';

    public array $target_roles = [];

    public array $target_modules = [];

    public bool $publishNow = true;

    public function mount(?PlatformAnnouncement $announcement = null): void
    {
        if ($announcement && $announcement->exists) {
            $this->announcement = $announcement;
            $this->title = $announcement->title;
            $this->summary = $announcement->summary;
            $this->body_markdown = $announcement->body_markdown;
            $this->category = $announcement->category;
            $this->help_url = (string) ($announcement->help_url ?? '');
            $this->target_roles = (array) ($announcement->target_roles ?? []);
            $this->target_modules = (array) ($announcement->target_modules ?? []);
            $this->publishNow = $announcement->published_at !== null;
        }
    }

    public function save(): void
    {
        $validated = $this->validate([
            'title' => ['required', 'string', 'max:160'],
            'summary' => ['required', 'string', 'max:300'],
            'body_markdown' => ['required', 'string', 'max:20000'],
            'category' => ['required', Rule::in(array_keys(PlatformAnnouncement::CATEGORIES))],
            'help_url' => ['nullable', 'url:http,https', 'max:500'],
            'target_roles' => ['array'],
            'target_roles.*' => [Rule::in(array_keys(self::ROLE_OPTIONS))],
            'target_modules' => ['array'],
            'target_modules.*' => [Rule::in(array_keys(AddonModulePricing::MODULES))],
            'publishNow' => ['boolean'],
        ]);

        $slugBase = Str::slug($validated['title']) ?: 'novidade';
        $slug = $this->announcement?->slug ?? $slugBase.'-'.Str::lower(Str::random(6));

        $payload = [
            'title' => $validated['title'],
            'slug' => $slug,
            'summary' => $validated['summary'],
            'body_markdown' => $validated['body_markdown'],
            'category' => $validated['category'],
            'help_url' => $validated['help_url'] ?: null,
            'target_roles' => array_values(array_filter($this->target_roles)) ?: null,
            'target_modules' => array_values(array_filter($this->target_modules)) ?: null,
            'published_at' => $this->publishNow ? ($this->announcement?->published_at ?? now()) : null,
            'created_by' => $this->announcement?->created_by ?? auth()->id(),
        ];

        if ($this->announcement) {
            $this->announcement->update($payload);
        } else {
            PlatformAnnouncement::create($payload);
        }

        session()->flash('status', 'Novidade salva.');
        $this->redirectRoute('superadmin.announcements.index', navigate: true);
    }

    public function render()
    {
        return view('livewire.super-admin.announcements.form', ['moduleOptions' => AddonModulePricing::MODULES])
            ->layout('layouts.app', ['title' => $this->announcement ? 'Editar novidade' : 'Nova novidade']);
    }
}
