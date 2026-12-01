<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
    <meta name="robots" content="noindex, nofollow">
    <title>Totem sem conexão</title>
    <style>
        html, body { height: 100%; margin: 0; }
        body { display: flex; align-items: center; justify-content: center; flex-direction: column; gap: 2vmin; padding: 6vmin; text-align: center;
               font-family: ui-sans-serif, system-ui, sans-serif; background: #fff; color: #18181b; }
        h1 { font-size: clamp(28px, 6vmin, 72px); margin: 0; }
        p { font-size: clamp(20px, 3vmin, 36px); margin: 0; color: #3f3f46; }
    </style>
</head>
<body>
    <h1>Estamos sem conexão</h1>
    <p>Tentando reconectar sozinho. Se demorar, chame um atendente.</p>
    <script>
        // Volta para o totem assim que a rede responder.
        setInterval(function () {
            fetch('/totem/manifest.webmanifest', { cache: 'no-store' })
                .then(function (r) { if (r.ok) { location.replace('/totem/'); } })
                .catch(function () {});
        }, 5000);
    </script>
</body>
</html>
