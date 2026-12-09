<?php

namespace FluentCrm\App\Services\Libs\Emogrifier;

use FluentEmogrifier\Vendor\TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;

/**
 * CSS inliner that keeps smartcodes in URL attributes as written.
 *
 * libxml's HTML serializer percent-encodes href, src, action and name values. Smartcodes resolved
 * after the design template (such as {{crm.unsubscribe_url}}) would reach the parser as
 * %7B%7Bcrm.unsubscribe_url%7D%7D and never be replaced. Right before serializing, each smartcode
 * in those attributes is swapped for a token of letters and digits, which libxml leaves alone, and
 * put back in the HTML afterwards. CSS selectors were already matched against the real values.
 */
class SmartCodeSafeInliner extends CssToInlineStyles
{
    // Declared ": string" so this still loads if a sibling plugin (FluentCart, FluentCommunity) ships a
    // copy of the same scoped parent that adds the return type; PHP allows a child to add one.
    protected function getHtmlFromDocument(\DOMDocument $document): string
    {
        $smartCodes = $this->protectUrlSmartCodes($document);

        $html = parent::getHtmlFromDocument($document);

        return $smartCodes ? strtr($html, $smartCodes) : $html;
    }

    /**
     * Replace the smartcodes in URL attribute values with tokens.
     *
     * Only smartcodes without quotes or angle brackets are swapped, and "&" is written as "&amp;"
     * when one is put back, as libxml would write it, so a restored smartcode cannot end the
     * attribute or change its meaning. Anything else is left to libxml, as before.
     *
     * @param \DOMDocument $document
     * @return array token => smartcode as it must appear in the serialized HTML
     */
    private function protectUrlSmartCodes(\DOMDocument $document)
    {
        $attributes = (new \DOMXPath($document))->query('//@href | //@src | //@action | //@name');
        if (!$attributes || !$attributes->length) {
            return [];
        }

        $tokenPrefix = 'fcrmsc' . bin2hex(random_bytes(6));
        $smartCodes = [];

        // Collected first, since the values are rewritten below.
        foreach (iterator_to_array($attributes) as $attribute) {
            $value = $attribute->value;
            if (strpos($value, '{{') === false && strpos($value, '##') === false) {
                continue;
            }

            $protected = preg_replace_callback(
                '/\{\{[^{}"\'<>]*?\}\}|##[^#"\'<>]*?##/',
                function ($match) use ($tokenPrefix, &$smartCodes) {
                    $token = $tokenPrefix . 'n' . count($smartCodes) . 'x';
                    $smartCodes[$token] = str_replace('&', '&amp;', $match[0]);
                    return $token;
                },
                $value
            );

            // On a PCRE failure the value stays as it is and libxml escapes it, as before.
            if ($protected !== null && $protected !== $value) {
                // setAttribute() stores the text as is; writing DOMAttr::$value would read "&" as an entity.
                $attribute->ownerElement->setAttribute($attribute->nodeName, $protected);
            }
        }

        return $smartCodes;
    }
}
