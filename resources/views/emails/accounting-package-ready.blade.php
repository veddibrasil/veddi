<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pacote do contador pronto</title>
</head>
<body style="font-family: Arial, sans-serif; background: #f5f5f5; margin: 0; padding: 0; color: #333;">
<div style="max-width: 600px; margin: 40px auto; background: #fff; border-radius: 12px; overflow: hidden; box-shadow: 0 2px 16px rgba(0,0,0,.10);">
    <div style="background: linear-gradient(135deg, #5c0079 0%, #7A00A3 60%, #9B10C8 100%); padding: 28px 40px; text-align: center;">
        <h1 style="color: #fff; margin: 0; font-size: 22px; font-weight: 800;">Veddi</h1>
        <p style="color: rgba(255,255,255,0.70); margin: 6px 0 0; font-size: 13px; font-weight: 600; text-transform: uppercase;">Pacote do contador</p>
    </div>
    <div style="padding: 32px 40px;">
        <h2 style="font-size: 20px; margin: 0 0 8px; color: #111;">Olá, {{ $user->name }}!</h2>
        <p style="font-size: 15px; line-height: 1.7; color: #555;">
            O pacote de <strong>{{ $package->month->format('m/Y') }}</strong> da empresa <strong>{{ $company->name }}</strong>
            está pronto ({{ $package->files_count }} {{ $package->files_count === 1 ? 'arquivo' : 'arquivos' }}).
        </p>
        @if(! empty($package->warnings))
            <p style="font-size: 14px; line-height: 1.6; color: #92400e; background: #fffbeb; border: 1px solid #fde68a; border-radius: 8px; padding: 12px 16px;">
                O pacote tem {{ count($package->warnings) }} {{ count($package->warnings) === 1 ? 'aviso' : 'avisos' }}. Veja o arquivo LEIA-ME.txt dentro do ZIP.
            </p>
        @endif
        <div style="text-align: center; margin: 28px 0;">
            <a href="{{ url('/admin/finance/accountant') }}"
               style="display: inline-block; background: #7A00A3; color: #fff; text-decoration: none; padding: 14px 36px; border-radius: 8px; font-weight: 800; font-size: 15px;">
                Abrir e baixar o pacote →
            </a>
        </div>
        <p style="font-size: 13px; color: #aaa; line-height: 1.6; margin: 0;">
            O download exige login. DRE, vendas e imposto do pacote são estimativas gerenciais, não substituem a apuração do contador.
        </p>
    </div>
    <div style="padding: 16px 40px; text-align: center; font-size: 12px; color: #aaa; border-top: 1px solid #f0f0f0; background: #fafafa;">
        &copy; {{ date('Y') }} Veddi. <a href="mailto:contato@veddi.com.br" style="color: #9333ea; text-decoration: none;">contato@veddi.com.br</a>
    </div>
</div>
</body>
</html>
