<?php

namespace Seiger\sSeo\Support;

use EvolutionCMS\Core;
use Seiger\sArticles\Models\sArticle;

/**
 * Adapt SEO values to the sArticles Evo UI modal. Livewire receives editable
 * scalars only. The article, locale and site are resolved again on the server.
 *
 * @since 2.0.0
 */
final class ArticleSeoModal
{
    private const DEFAULTS = [
        'robots' => '', 'meta_title' => '', 'meta_description' => '', 'meta_keywords' => '',
        'canonical_url' => '', 'exclude_from_sitemap' => false, 'priority' => '0.5', 'changefreq' => 'weekly',
    ];

    /**
     * Return either a single SEO group or one group for each language tab.
     *
     * @param list<string> $languages Server-side language keys, empty without sLang.
     * @param array<string, array<string, mixed>> $rows Authorized records by language.
     * @return array{seo: array} Scalar state for Livewire's create or edit form.
     * @since 2.0.0
     */
    public static function data(array $languages, array $rows = []): array
    {
        $groups = [];
        foreach ($languages ?: ['base'] as $lang) {
            $group = self::DEFAULTS;
            foreach ($group as $key => $fallback) {
                $value = $rows[$lang][$key] ?? $fallback;
                $group[$key] = match ($key) {
                    'priority' => number_format((float)$value, 1, '.', ''),
                    'exclude_from_sitemap' => (bool)$value,
                    default => (string)$value,
                };
            }
            $groups[$lang] = $group;
        }
        return ['seo' => $languages ? $groups : $groups['base']];
    }

    /**
     * Build native Evo UI fields for a standalone tab or a translated section.
     *
     * @param array $params sArticles field event, authorized before any model lookup.
     * @return list<array<string, mixed>> Field definitions with dotted Livewire keys.
     * @since 2.0.0
     */
    public static function fields(Core $core, array $params, int $id): array
    {
        $translated = ($params['multilingual'] ?? false) === true;
        $lang = $translated ? ($params['language'] ?? 'base') : 'base';
        if (!is_string($lang) || !preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,3}\z/', $lang)) {
            return [];
        }
        $prefix = $translated ? ($params['prefix'] ?? "seo.$lang.") : 'seo.';
        $layout = [
            'tab' => $translated ? ($params['tab'] ?? '') : 'seo',
            'section' => $translated ? ($params['section'] ?? 'relations') : '',
        ];
        $placeholders = self::placeholders($core, $params, $id, $lang);
        $fields = [];
        foreach (self::DEFAULTS as $name => $default) {
            $label = match ($name) {
                'canonical_url' => 'canonical',
                'changefreq' => 'change_frequency',
                default => $name,
            };
            $field = $layout + [
                'name' => $prefix . $name,
                'label' => 'sSeo::global.' . $label,
                'help' => 'sSeo::global.' . $label . '_help',
                'rules' => ['nullable', 'string'],
            ];
            if ($name === 'exclude_from_sitemap') {
                $field['type'] = 'checkbox';
                $field['rules'] = ['boolean'];
            } elseif (isset(ResourceSeoPayload::ENUMS[$name]) || $name === 'priority') {
                $field['type'] = 'select';
                $field['options_provider'] = 'articleModalOptions';
            } else {
                $field['type'] = $name === 'meta_description' ? 'textarea' : 'text';
                $field['placeholder'] = $placeholders[$name];
                if ($name === 'meta_description') {
                    $field['rows'] = 3;
                }
                if (isset(ResourceSeoPayload::TEXT[$name])) {
                    $field['rules'][] = 'max:' . ResourceSeoPayload::TEXT[$name];
                }
            }
            if (!in_array($name, ['exclude_from_sitemap', 'priority', 'changefreq'], true)) {
                $field['span'] = 'full';
            }
            $fields[] = $field;
        }
        return $fields;
    }

    /**
     * Preview article templates with literal substitutions only. Allow the selected
     * translation to override stored values without executing snippets or chunks.
     *
     * @return array<string, string> Text hints, never persisted as article values.
     * @since 2.0.0
     */
    private static function placeholders(Core $core, array $params, int $id, string $lang): array
    {
        $data = $params['data'] ?? [];
        $source = (array)($data['translations'][$lang] ?? $data);
        $article = $params['article'] ?? $params['resource'] ?? null;
        if ($id > 0 && !$article && class_exists(sArticle::class)) {
            $article = sArticle::find($id);
        }
        if (is_object($article)) {
            $source += method_exists($article, 'getAttributes') ? $article->getAttributes() : get_object_vars($article);
            $source['link'] = $article->link ?? '';
        }
        $context = ['id' => $id, 'resource_type' => 'article', 'lang' => $lang] + $source;
        $preview = ['canonical_url' => is_string($source['link'] ?? null) ? $source['link'] : ''];
        foreach (['meta_title', 'meta_description', 'meta_keywords'] as $name) {
            $fallback = $name === 'meta_keywords' ? '[*pagetitle*], [*longtitle*]' : '[*pagetitle*] - [(site_name)]';
            $template = (string)$core->getConfig("sseo_{$name}_article_{$lang}", $fallback);
            $text = preg_replace_callback('/\[\*([^\]]+)\*\]|\[\(([^\]]+)\)\]|\[\+([^\]]+)\+\]/',
                static function (array $match) use ($context, $core): string {
                    $key = end($match);
                    $value = data_get($context, $key, static fn () => $core->getConfig($key, ''));
                    return is_scalar($value) ? (string)$value : '';
                }, $template);
            $preview[$name] = trim((string)$text, $name === 'meta_keywords' ? " \t\n\r," : " \t\n\r");
        }
        return $preview;
    }

    /**
     * Respond only to our select fields so other article option providers still run.
     *
     * @return list<array{value: string, label: string}> Allowed values for the requested field.
     * @since 2.0.0
     */
    public static function options(string $name): array
    {
        if (!preg_match('/\Aseo\.(?:[a-zA-Z][a-zA-Z0-9_-]{0,3}\.)?(robots|priority|changefreq)\z/', $name, $match)) {
            return [];
        }
        $values = $match[1] === 'priority'
            ? array_map(static fn (int $n): string => number_format($n / 10, 1, '.', ''), range(10, 0))
            : ResourceSeoPayload::ENUMS[$match[1]];

        return array_map(static fn (string $value): array => [
            'value' => $value, 'label' => $value === '' ? '-' : $value,
        ], $values);
    }
}
