<?php

namespace App\Services;

use Closure;
use JsonException;

class LensWorkspace
{
    private const PRE = 'r1|r2|r1mm|r2mm|media|axr2|pup|cornea|palp|but|schirmer|problema|note';
    private const LENS = 'rxs|rxc|rxa|rxadd|rxpris|rxbase|rb1|rb2|diam|zo|flangia|varie|s|c|a|add|tipo|barcode|marca|prodotto|durata|note|visnat|viscorr';
    private const DEFINITIVE = 'fornitore|lotto|scadenza|materiale|colore|ce|prezzo';

    public static function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || strlen($value) > 65536 || ! self::valid($value)) {
            $fail('The contact lens workspace has an invalid format or exceeds its allowed size.');
        }
    }

    private static function keys(object $value, array $keys): bool
    {
        $actual = array_keys(get_object_vars($value));
        sort($actual);
        sort($keys);

        return $actual === $keys;
    }

    private static function date(string $value): bool
    {
        return $value === '' || (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]));
    }

    private static function valid(string $json): bool
    {
        try {
            $data = json_decode($json, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }
        if (! is_object($data) || ! self::keys($data, ['version', 'fields', 'controls']) || $data->version !== 1
            || ! is_object($data->fields) || ! is_object($data->controls) || ! self::keys($data->controls, ['dx', 'sx'])) {
            return false;
        }
        $fields = get_object_vars($data->fields);
        if (count($fields) > 500) {
            return false;
        }
        foreach ($fields as $key => $value) {
            if (! self::field((string) $key, $value)) {
                return false;
            }
        }
        foreach (['dx', 'sx'] as $eye) {
            $rows = $data->controls->$eye;
            if (! is_array($rows) || count($rows) > 50) {
                return false;
            }
            foreach ($rows as $row) {
                if (! is_object($row) || ! self::keys($row, ['data', 'commento', 'es', 'sostituzione'])
                    || ! is_string($row->data) || ! self::date($row->data)
                    || ! is_string($row->commento) || mb_strlen($row->commento) > 5000
                    || ! is_bool($row->es) || ! is_bool($row->sostituzione)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function field(string $key, mixed $value): bool
    {
        if (preg_match('/\A(?:ctr_(?:dx|sx)_(?:rinnovo1|rinnovo2|es|sost)|for_avvisato)\z/', $key)) {
            return is_bool($value);
        }
        if (! is_string($value) || mb_strlen($value) > 5000) {
            return false;
        }
        if (preg_match('/\A(?:len_(?:dx|sx)_scadenza|ctr_(?:dx|sx)_data|conf_(?:data|datap)|for_(?:pross|prossc|scad|consegna)|global_(?:pross|scad))\z/', $key)) {
            return self::date($value);
        }
        if ($key === 'conf_file') {
            return mb_strlen($value) <= 255 && ! preg_match('~[\\\\/\x00-\x1f:]~', $value);
        }
        $eye = '(?:dx|sx)';
        $lens = self::LENS;

        return (bool) preg_match('/\A(?:'
            .'pre_'.$eye.'_(?:'.self::PRE.')'
            .'|pro_'.$eye.'_(?:'.$lens.')'
            .'|len_'.$eye.'_(?:'.$lens.'|'.self::DEFINITIVE.')'
            .'|ctr_'.$eye.'_(?:validita|controlli|maxrin|commento)'
            .'|for_'.$eye.'_(?:barcode|tipo|geometria|famiglia|durata|marca|prodotto|conf|descrizione|lotto|qta|prezzo|sc|fornitore|stato)'
            .'|for_(?:cod|n|durata|controlli|note|sconto|promo|op)'
            .'|conf_(?:numero|prescr|note)'
            .'|global_(?:operatore|controllato|liquidi|dx|sx)'
            .'|serv_(?:[0-9]|[12][0-9])_(?:barcode|descr|lotto|qta|prezzo|sc|civa|iva)'
            .')\z/', $key);
    }
}
