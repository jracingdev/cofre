<?php

declare(strict_types=1);

namespace App\Servicos;

use OTPHP\TOTP;

/**
 * Segredo TOTP no tamanho que os autenticadores comuns aceitam.
 * O otphp 11, sem tamanho, sorteia 64 bytes: 103 caracteres em base32, que não
 * fecham em blocos de 8. O Google Authenticator e o Microsoft Authenticator
 * ignoram o pedaço final e geram outro código. 20 bytes viram 32 caracteres.
 */
final class TotpPadrao
{
    public const BYTES = 20;

    public static function gerar(): string
    {
        return TOTP::generate(null, self::BYTES)->getSecret();
    }

    public static function uri(string $conta, string $segredo): string
    {
        $totp = TOTP::create($segredo);
        $totp->setLabel($conta);
        $totp->setIssuer('Broquel');
        $base = $totp->getProvisioningUri();
        $query = [];
        $qs = parse_url($base, PHP_URL_QUERY);
        if (is_string($qs)) {
            parse_str($qs, $query);
        }
        $query['secret'] = $segredo;
        $query['issuer'] = 'Broquel';
        $query['algorithm'] = 'SHA1';
        $query['digits'] = '6';
        $query['period'] = '30';
        $caminho = (string) parse_url($base, PHP_URL_PATH);

        return 'otpauth://totp'.$caminho.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
