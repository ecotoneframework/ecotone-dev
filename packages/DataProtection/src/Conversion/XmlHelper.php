<?php

declare(strict_types=1);

namespace Ecotone\DataProtection\Conversion;

use const LIBXML_NOCDATA;

use function simplexml_load_string;

use SimpleXMLElement;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 */
class XmlHelper
{
    public static function arrayToXml(array $array): string
    {
        $xml = new SimpleXMLElement('<result/>');

        self::addToXml($array, $xml);

        return $xml->asXML();
    }

    public static function xmlToArray(string $xmlString): array
    {
        $xml = simplexml_load_string($xmlString, 'SimpleXMLElement', LIBXML_NOCDATA);

        return json_decode(json_encode($xml, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function addToXml(array $array, SimpleXMLElement $xml): void
    {
        foreach ($array as $key => $value) {
            foreach (is_array($value) && $value !== [] && array_is_list($value) ? $value : [$value] as $element) {
                $child = $xml->addChild((string) $key);
                if (is_array($element)) {
                    self::addToXml($element, $child);
                } elseif ($element !== null) {
                    $child[0] = (string) $element;
                }
            }
        }
    }
}
