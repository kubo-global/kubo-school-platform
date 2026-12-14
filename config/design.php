<?php

/*
 * The rules kubo:design-check holds the views to. docs/design-system.md says
 * why each one exists.
 *
 * A rule with a baseline is a ratchet: the count may go down, never up. When a
 * change brings a count below its baseline, lower the baseline in the same
 * change so it cannot creep back.
 */

return [
    'views' => 'resources/views',

    // Pages that are not part of a school's KUBO: the public demo runs on the
    // internet and may load what it likes.
    'skip' => [
        'pages/demo/',
    ],

    'rules' => [
        'offline' => [
            'says' => 'Loads a font, script or style from the internet. A school server has none.',
            'pattern' => '~https?://(fonts\.googleapis|fonts\.bunny|fonts\.gstatic|cdn\.|unpkg\.com|cdnjs\.)~',
            'baseline' => 0,
        ],
        'blur' => [
            'says' => 'A blur filter. Slow on a cheap phone, and text over it has no fixed contrast.',
            'pattern' => '~\b(backdrop-blur(-\w+)?|blur-(sm|md|lg|xl|2xl|3xl|\[[^\]]+\]))\b~',
            'baseline' => 0,
        ],
        'see-through' => [
            'says' => 'A see-through white surface or field, whose contrast depends on what is behind it.',
            'pattern' => '~\b(bg-white/\d+|placeholder-white|border-white/\d+)~',
            'baseline' => 3,
        ],
        'near-black' => [
            'says' => 'A near-black surface. The main action is brand blue (x-button).',
            'pattern' => '~(?<![\w:-])(?:hover:|active:|focus:)?bg-(gray-800|gray-900|gray-950|black)\b~',
            'baseline' => 114,
        ],
        'small-text' => [
            'says' => 'Text under 14px (text-xs, text-[10px] and the like). The smallest text is text-sm (14px), body text is 16px.',
            'pattern' => '~\btext-(?:xs\b|\[(?:[0-9]|1[0-3])(?:\.\d+)?px\]|\[0?\.[0-8]\d*rem\])~',
            'baseline' => 399,
        ],
        'off-palette' => [
            'says' => 'A colour family outside the KUBO palette (the brand tokens, indigo, gray, green, red, amber, pink).',
            'pattern' => '~\b(?:text|bg|border|ring|from|to|via|fill|stroke)-(emerald|slate|zinc|neutral|stone|purple|fuchsia|violet|teal|cyan|sky|lime|rose|orange)-\d{2,3}\b~',
            'baseline' => 23,
        ],
    ],

    // Colour pairs from the @theme in resources/css/app.css that must keep their
    // contrast: [text or mark, background, minimum ratio, what it is].
    'contrast' => [
        ['ink', 'white', 7.0, 'body text'],
        ['ink', 'canvas', 7.0, 'body text on the canvas'],
        ['ink-muted', 'white', 4.5, 'hints and secondary text'],
        ['ink-muted', 'canvas', 4.5, 'hints on the canvas'],
        ['ink', 'brand-yellow', 4.5, 'text on the main button'],
        ['white', 'brand-blue', 4.5, 'text on the entry band and the other login'],
        ['brand-blue-dark', 'white', 4.5, 'blue text: links and secondary buttons'],
        ['control', 'white', 3.0, 'field and checkbox edges'],
        ['focus', 'white', 3.0, 'the focus ring on white'],
        ['focus', 'canvas', 3.0, 'the focus ring on the canvas'],
        ['white', 'red-700', 4.5, 'text on a danger button'],
        ['red-700', 'white', 4.5, 'error text'],
        ['green-700', 'white', 4.5, 'success text'],
    ],
];
