<?php

use App\Support\Caisse;

if (!function_exists('fcfa')) {
    /** Montant au format « 1 250 000 F » (signé si demandé). */
    function fcfa(int|float|null $value, bool $signed = false): string
    {
        return Caisse::formatF($value, $signed);
    }
}

if (!function_exists('fpdv')) {
    /** Numéro PDV au format « 76 00 00 01 ». */
    function fpdv(?string $raw): string
    {
        return Caisse::formatPdv($raw);
    }
}

if (!function_exists('ecart_class')) {
    function ecart_class(?int $v): string
    {
        return $v === null ? 'muted' : ($v === 0 ? 'pos' : 'neg');
    }
}
