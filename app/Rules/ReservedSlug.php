<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ReservedSlug implements ValidationRule
{
    /**
     * Slugs reservados pelas rotas do sistema.
     * Nenhuma empresa pode usar estes valores como slug.
     */
    private const RESERVED = [
        // Rotas públicas
        'gestor', 'entregador', 'avaliar', 'loja', 'cotacao', 'sitemap-lojas.xml',
        'cadastro',
        'dev',
        'webhooks',
        'api',
        'payment',
        'totem',
        'painel-senhas',
        'm', // pedido pelo QR da mesa (/m/{token})
        // GET de um segmento registrados antes de /{company} (ver routes/web.php): o slug igual
        // abriria a rota fixa no lugar do chat da empresa.
        'health',
        'up',
        'termos-de-uso',
        'politica-de-privacidade',
        'politica-de-cancelamento',
        'politica-de-entrega',
        // Pastas e prefixos servidos fora do chat (public/, Livewire, storage:link)
        'build',
        'images',
        'js',
        'favicon',
        'storage',
        'livewire',
        // Painéis
        'admin',
        'superadmin',
        'settings',
        // Autenticação (Fortify / Laravel)
        'login',
        'logout',
        'register',
        'password',
        'email',
        'two-factor',
        'user',
        'profile',
        // Comuns para prevenção
        'app',
        'www',
        'mail',
        'ftp',
        'blog',
        'help',
        'status',
        'cdn',
        'static',
        'docs',
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (in_array(strtolower($value), self::RESERVED, true)) {
            $fail('Este endereço é reservado pelo sistema e não pode ser utilizado.');
        }
    }
}
