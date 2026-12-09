<?php

namespace FluentCrm\App\Services;

/** Resolves generated Vue plural rows using the loaded WordPress catalog. */
class TransPlurals
{
    const RULE_KEY = "\0plural_forms";

    /**
     * Export catalog forms in msgstr order and preserve plain gettext overrides
     * for pairs that have no plural translation (including older language packs).
     */
    public static function resolve(array $strings, $domain)
    {
        $catalog = get_translations_for_domain($domain);
        $entries = [];
        $rule = null;
        $samples = [];
        $singleForm = false;

        if (is_textdomain_loaded($domain)) {
            // Modern MO files index by singular and join forms with NUL. PHP
            // catalogs can also store the full pair as the key. POMO uses objects.
            $entries = $catalog instanceof \WP_Translations
                ? \WP_Translation_Controller::get_instance()->get_entries($domain)
                : $catalog->entries;
            $headers = array_change_key_case((array) $catalog->headers);
            list($rule, $samples, $singleForm) = self::pluralRule($headers['plural-forms'] ?? '');
        }

        foreach ($strings as $key => $noop) {
            if (!is_array($noop)) {
                continue;
            }

            $singular = $noop['singular'];
            $plural = $noop['plural'];
            $entry = $entries[$key] ?? $entries[$singular] ?? null;
            $forms = [];

            if (is_object($entry) && $entry->is_plural) {
                $forms = $entry->translations;
            } elseif (is_string($entry) && (isset($entries[$key]) || strpos($entry, "\0") !== false)) {
                $forms = explode("\0", $entry);
            } elseif (is_string($entry) && $singleForm && !isset($entries[$plural])) {
                // MO strips the plural key even in languages with a single form.
                $forms = [$entry];
            }

            // Keep the WordPress ngettext filters that can supply plural entries
            // even when the catalog does not contain this pair.
            $filtered = [];
            $hasOverride = false;
            foreach ($samples as $index => $count) {
                $form = translate_nooped_plural($noop, $count, $domain);
                $filtered[$index] = $form;
                if (!$forms && $form !== $catalog->translate_plural($singular, $plural, $count)) {
                    $hasOverride = true;
                }
            }
            // A higher-priority legacy MO can shadow the plural row returned
            // by get_entries(). Keep its separate translations in that case.
            if ($forms && isset($entries[$plural]) && count(array_unique($filtered)) === 1
                && array_diff_assoc($filtered, $forms) && $catalog->translate($plural) !== $plural) {
                $forms = [];
            }
            if ($forms || $hasOverride) {
                // Keep any forms reached only by counts outside the sample range.
                $forms = $filtered + $forms;
                ksort($forms);
                $strings[$key] = $forms;
                $strings[self::RULE_KEY] = $rule;
                continue;
            }

            unset($strings[$key]);
            foreach ([$singular, $plural] as $text) {
                // gettext filters also run on sites without a language pack.
                $translated = translate($text, $domain);
                if ($translated !== $text && !isset($strings[$text])) {
                    $strings[$text] = $translated;
                }
            }
        }

        return $strings;
    }

    /** Validate the catalog rule and find representative counts for WordPress filters. */
    private static function pluralRule($header)
    {
        if (preg_match('/^\s*nplurals\s*=\s*(\d+)\s*;\s+plural\s*=\s*(.+)$/', $header, $matches)) {
            if (!class_exists('Plural_Forms')) {
                require_once ABSPATH . WPINC . '/pomo/plural-forms.php';
            }
            try {
                $expression = rtrim(trim($matches[2]), ';');
                $parser = new class($expression) extends \Plural_Forms {
                    /** Export WordPress's parsed postfix instructions without executable code. */
                    public function program()
                    {
                        return array_map(function ($token) {
                            return $token[0] === 'var' ? 'n' : $token[1];
                        }, $this->tokens);
                    }
                };
                $samples = [];
                for ($n = 0; $n < 200; $n++) {
                    $index = (int) $parser->get($n);
                    if (!isset($samples[$index])) {
                        $samples[$index] = $n;
                    }
                }
                return [$parser->program(), $samples, (int) $matches[1] === 1];
            } catch (\Exception $e) {
                // WordPress uses English grammar when it cannot parse the header.
            }
        }
        return [['n', 1, '!='], [0 => 1, 1 => 0], false];
    }
}
