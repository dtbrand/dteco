<?php

namespace DTBrand;

require_once __DIR__ . '/Database.php';

/**
 * HomeHero — video + poster for the two home page hero slides, managed in Admin > Media > Home Hero Videos.
 * Stored in `settings` as home_hero_{n}_video / home_hero_{n}_poster ('' = removed).
 */
class HomeHero
{
    public const SLIDES = [
        1 => [
            'label' => 'Slide 1 — Curated. Fresh. Always on Trend.',
            'video' => '/assets/images/uploads/dt_20260828_014351_46a2137a.mp4',
            'poster' => '/assets/images/uploads/dt_20260828_213539_afb8ec67.jpg',
            'fallback' => '/assets/images/product1.png',
        ],
        2 => [
            'label' => 'Slide 2 — Surat Factory Rates. Zero Middlemen.',
            'video' => '/assets/images/uploads/dt_20260828_213600_8d474427.mp4',
            'poster' => '/assets/images/uploads/dt_20260828_213617_6463526c.jpg',
            'fallback' => '/assets/images/product2.png',
        ],
    ];

    public static function keys(): array
    {
        $keys = [];
        foreach (array_keys(self::SLIDES) as $n) {
            $keys[] = "home_hero_{$n}_video";
            $keys[] = "home_hero_{$n}_poster";
        }
        return $keys;
    }

    private static function exists(string $url): bool
    {
        return $url !== '' && $url[0] === '/' && is_file(dirname(__DIR__) . $url);
    }

    /** Resolved media per slide: video ('' when none), poster (always something to show). */
    public static function slides(): array
    {
        $saved = [];
        $marks = implode(',', array_fill(0, count(self::keys()), '?'));
        foreach (Database::query("SELECT key_name, `value` FROM settings WHERE key_name IN ($marks)", self::keys()) as $r) {
            $saved[$r['key_name']] = (string)$r['value'];
        }
        $out = [];
        foreach (self::SLIDES as $n => $d) {
            $video = $saved["home_hero_{$n}_video"] ?? (self::exists($d['video']) ? $d['video'] : '');
            $poster = $saved["home_hero_{$n}_poster"] ?? (self::exists($d['poster']) ? $d['poster'] : '');
            $out[$n] = [
                'label' => $d['label'],
                'video' => $video,
                'poster' => $poster,
                'display_poster' => $poster !== '' ? $poster : $d['fallback'],
                'fallback' => $d['fallback'],
            ];
        }
        return $out;
    }
}
