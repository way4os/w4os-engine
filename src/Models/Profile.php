<?php

declare(strict_types=1);

namespace W4OS\Engine\Models;

use W4OS\Engine\Forms\ItemForm;

/**
 * The page of a profile as data, the same for every site: what anybody sees of an avatar, as the viewers show it. Its banner
 * over every tab, its sections in the order of the tabs of the viewers, each with what it shows, and the one it opens on. It
 * is read from the form of an avatar (Avatar::itemForm(): its fields marked for the banner, its sections, each a group of
 * fields or a list of its own); a site draws the tabs with its own framework and decides nothing of what they hold.
 *
 *     Profile::page($avatar->form(), $avatar->detail(), ['posts' => fn () => [...], 'picks' => ..., 'classifieds' => ..., 'groups' => ..., 'avatar' => fn ($uuid) => 'Bob Root']);
 *
 * A field shown has its `name`, its `label` (a key of the catalog; null for a value that reads alone), its `type` and its
 * `value`; with them `text` (the key of the text of a choice, the name of an avatar) or `texts` (the keys of the boxes checked).
 * What the avatar did not publish ("Show in search") is not shown at all.
 */
final class Profile
{
    /** The fields of a group its page never shows: the viewer has its key, and whether it is published is not for a visitor. */
    private const HIDDEN = ['uuid', 'published'];

    /** The sections a viewer is shown: its own windows show the rest. */
    private const VIEWER = ['feed', 'about', 'interests'];

    /**
     * @param array<string,mixed> $avatar the avatar (Avatar::detail())
     * @param array<string,\Closure> $lists what its lists hold, each asked only when its section shows: `posts`, `picks`,
     *        `classifieds`, `groups` (their rows), and `avatar`, the name of an avatar by its UUID (its partner)
     * @param array{client?:string,feedOnly?:bool} $options `client` viewer for a page shown in a viewer; `feedOnly` its stream alone
     * @return array{name:string,published:bool,banner:array<string,mixed>,sections:list<array<string,mixed>>,open:?string}
     */
    public static function page(ItemForm $form, array $avatar, array $lists = [], array $options = []): array
    {
        $name = (string) ($avatar['name'] ?? '');
        if (empty($avatar['published'])) {
            return ['name' => $name, 'published' => false, 'banner' => ['picture' => null, 'title' => '', 'fields' => []], 'sections' => [], 'open' => null];
        }
        $shown = match (true) {
            (bool) ($options['feedOnly'] ?? false) => ['feed'],
            ($options['client'] ?? '') === 'viewer' => self::VIEWER,
            default => null,
        };
        $inBanner = $form->banner();
        $banner = ['picture' => null, 'title' => trim((string) ($avatar['title'] ?? '')), 'fields' => []];
        foreach ($form->fields as $field) {
            if (!in_array($field['name'], $inBanner, true)) {
                continue;
            }
            if ($field['type'] === 'picture') {
                $banner['picture'] = self::picture($avatar[$field['name']] ?? null);
                continue;
            }
            // Its name is the title of the page
            if ($field['name'] === 'name' || ($said = self::field($field, $avatar, $lists)) === null) {
                continue;
            }
            $banner['fields'][] = ($field['bare'] ?? false) ? ['label' => null] + $said : $said;
        }
        $banner['fields'] = array_map(static fn(array $field): array => ['name' => $field['name'], 'label' => $field['label']] + array_diff_key($field, ['name' => 1, 'label' => 1]), $banner['fields']);

        $sections = [];
        foreach ($form->sections as $section) {
            if ($shown !== null && !in_array($section['name'], $shown, true)) {
                continue;
            }
            if (isset($section['items'])) {
                $rows = array_values(isset($lists[$section['items']]) ? ($lists[$section['items']])() : []);
                $sections[] = $section + ['rows' => $rows, 'empty' => $rows === []];
                continue;
            }
            $fields = [];
            foreach ($form->fields as $field) {
                if (($field['group'] ?? null) !== ($section['group'] ?? null) || in_array($field['name'], [...$inBanner, ...self::HIDDEN], true) || ($field['writeOnly'] ?? false)) {
                    continue;
                }
                ($said = self::field($field, $avatar, $lists)) === null || ($fields[] = $said);
            }
            // Its groups under its about, as the viewer lists them: one of another grid with the name of that grid
            if ($section['name'] === 'about' && isset($lists['groups']) && ($groups = ($lists['groups'])()) !== []) {
                $fields[] = ['name' => 'groups', 'label' => 'profile_groups', 'type' => 'list', 'value' => array_map(
                    static fn(array $group): array => ['text' => (string) ($group['name'] ?? '')]
                        + (($group['local'] ?? true) || trim((string) ($group['grid'] ?? '')) === '' ? [] : ['note' => trim((string) $group['grid'])]),
                    array_values($groups),
                )];
            }
            $sections[] = ['name' => $section['name'], 'label' => $section['label'], 'fields' => $fields, 'empty' => $fields === []];
        }
        // It opens on the first that has something, the first when none has
        $full = array_values(array_filter($sections, static fn(array $section): bool => !$section['empty']));

        return ['name' => $name, 'published' => true, 'banner' => $banner, 'sections' => $sections, 'open' => $full[0]['name'] ?? $sections[0]['name'] ?? null];
    }

    /**
     * A field as the page shows it, null for one with nothing to show: an empty text, a web address that is none, no box checked,
     * a picture that is the default one.
     *
     * @param array<string,mixed> $field a field of the form
     * @param array<string,mixed> $avatar
     * @param array<string,\Closure> $lists
     * @return ?array<string,mixed>
     */
    private static function field(array $field, array $avatar, array $lists): ?array
    {
        $value = $avatar[$field['name']] ?? null;
        $said = ['name' => (string) $field['name'], 'label' => (string) ($field['label'] ?? ''), 'type' => (string) $field['type']];

        switch ($field['type']) {
            case 'picture':
                $picture = self::picture($value);

                return $picture === null ? null : $said + ['value' => $picture];
            case 'datetime':
                return (int) $value > 0 ? $said + ['value' => (int) $value] : null;
            case 'url':
                return preg_match('#^https?://#i', trim((string) $value)) === 1 ? $said + ['value' => trim((string) $value)] : null;
            case 'boolean':
                return $value === null ? null : $said + ['value' => (bool) $value];
            case 'checkboxes':
                $checked = array_values(array_filter((array) $value, static fn($name): bool => is_string($name) && $name !== ''));
                if ($checked === []) {
                    return null;
                }

                return $said + ['value' => $checked, 'texts' => array_combine($checked, array_map(static fn(string $name): string => (string) ($field['options'][$name] ?? $name), $checked))];
            case 'select':
                if (!is_scalar($value) || (string) $value === '') {
                    return null;
                }
                $text = $field['options'][(string) $value] ?? null;

                return $said + ['value' => (string) $value] + ($text === null ? [] : ['text' => (string) $text]);
            case 'avatar':
                // Another avatar: its name, for a site to link to its profile; one that is no more is not shown
                $other = is_string($value) && $value !== '' && isset($lists['avatar']) ? ($lists['avatar'])($value) : null;

                return $other === null ? null : $said + ['value' => $value, 'text' => (string) $other];
            default:
                return is_scalar($value) && trim((string) $value) !== '' ? $said + ['value' => trim((string) $value)] : null;
        }
    }

    /** The asset of a picture, null for none (the null key). */
    private static function picture(mixed $value): ?string
    {
        return is_string($value) && trim($value, '0-') !== '' ? $value : null;
    }
}
