<x-layouts::auth :title="__('Sem acesso liberado')">
    <div class="flex flex-col gap-6 text-center">
        <x-auth-header
            :title="__('Seu acesso ainda não foi liberado')"
            :description="__('Sua conta não tem nenhuma tela liberada nesta empresa. Peça ao administrador para liberar as permissões do seu usuário.')"
        />

        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <flux:button type="submit" variant="primary" class="w-full" data-test="no-access-logout">
                {{ __('Sair') }}
            </flux:button>
        </form>
    </div>
</x-layouts::auth>
