<?php

namespace App\Support\CardTerminal;

use Illuminate\Support\Str;

/**
 * Credenciadora pelo texto `adquirente` do ConnectTEF. O contrato não fixa os valores possíveis, por isso a
 * busca ignora acento, caixa, espaço e pontuação e considera os apelidos de config/acquirers.php.
 */
class Acquirers
{
    /** @return array{name: string, cnpj: string, remote_abort: bool}|null */
    public static function find(?string $reported): ?array
    {
        $key = self::key((string) $reported);

        if ($key === '') {
            return null;
        }

        foreach ((array) config('acquirers') as $code => $acquirer) {
            $accepted = array_map(self::key(...), [(string) $code, $acquirer['name'], ...($acquirer['aliases'] ?? [])]);

            if (in_array($key, $accepted, true)) {
                return ['name' => $acquirer['name'], 'cnpj' => $acquirer['cnpj'], 'remote_abort' => (bool) ($acquirer['remote_abort'] ?? false)];
            }
        }

        return null;
    }

    /** A remoção da fila aborta a cobrança que já está na tela? Credenciadora desconhecida conta como não. */
    public static function abortsRemotely(?string $reported): bool
    {
        return self::find($reported)['remote_abort'] ?? false;
    }

    private static function key(string $value): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($value)));
    }
}
