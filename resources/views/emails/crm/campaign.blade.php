{{--
    E-mail do CRM do restaurante. Todo conteúdo do lojista chega como texto e sai escapado aqui
    ({{ }}); nada do que ele digita é HTML nem Blade.
--}}
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <title>{{ $subject }}</title>
</head>
<body style="margin:0;padding:0;background:#f4f4f5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#3f3f46;-webkit-text-size-adjust:100%;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f4f4f5;">
        <tr>
            <td align="center" style="padding:24px 12px;">
                <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:12px;overflow:hidden;">
                    <tr>
                        <td style="padding:28px 32px 8px;font-size:20px;font-weight:700;color:#18181b;">{{ $companyName }}</td>
                    </tr>
                    <tr>
                        <td style="padding:8px 32px 8px;font-size:15px;line-height:1.6;color:#3f3f46;">
                            @foreach ($paragraphs as $paragraph)
                                <p style="margin:0 0 14px;">{!! nl2br(e($paragraph)) !!}</p>
                            @endforeach
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:8px 32px 32px;">
                            <a href="{{ $menuUrl }}" target="_blank" style="display:inline-block;background:#18181b;color:#ffffff;text-decoration:none;font-weight:600;font-size:15px;padding:12px 22px;border-radius:8px;">Ver cardápio e pedir</a>
                        </td>
                    </tr>
                </table>
                <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;">
                    <tr>
                        <td style="padding:20px 32px;font-size:12px;line-height:1.6;color:#71717a;text-align:center;">
                            Você recebe este e-mail porque autorizou receber novidades de {{ $companyName }}.
                            <a href="{{ $unsubscribeUrl }}" target="_blank" style="color:#71717a;text-decoration:underline;">Não quero mais receber</a>.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
