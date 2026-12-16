<?php

/*
|--------------------------------------------------------------------------
| External systems
|--------------------------------------------------------------------------
|
| Every system outside the PIM that it talks to, as shown on Tools →
| Externe koppelingen. An outgoing HTTP call is counted for the first system
| whose `hosts` (the host or a parent domain) or `paths` (a substring of the
| path) match its URL; a call that matches none counts under `overig`.
|
| `expected_every_hours`: how often the system is normally contacted. A system
| that has been silent for longer gets a warning on the page.
|
*/

return [
    'systems' => [
        'woocommerce' => [
            'label'                => 'WooCommerce',
            'description'          => 'Productsync en voorraad naar de webshop.',
            'hosts'                => [],
            'paths'                => ['/wp-json/'],
            'expected_every_hours' => 24,
        ],
        'bol' => [
            'label'                => 'Bol.com',
            'description'          => 'Aanbiedingen, content en processtatussen via de Retailer API.',
            'hosts'                => ['bol.com'],
            'paths'                => [],
            'expected_every_hours' => 24,
        ],
        'brinker' => [
            'label'                => 'Brinker',
            'description'          => 'Voorraad van Brinker, elke nacht om 05:00.',
            'hosts'                => [parse_url((string) env('BRINKER_BASE_URL', 'https://www.brinker.nl'), PHP_URL_HOST) ?: 'brinker.nl'],
            'paths'                => [],
            'expected_every_hours' => 26,
        ],
        'eurogros' => [
            'label'                => 'Eurogros (SFTP)',
            'description'          => 'Voorraadlijst en EAN-bestanden van Eurogros, elke nacht om 06:00.',
            'hosts'                => [],
            'paths'                => [],
            'expected_every_hours' => 26,
        ],
        'competitors' => [
            'label'                => 'Concurrenten',
            'description'          => 'Prijzen van concurrerende webshops, elke nacht om 04:00 (Node-scraper).',
            'hosts'                => [],
            'paths'                => [],
            'expected_every_hours' => 26,
        ],
        'dropbox' => [
            'label'                => 'Dropbox',
            'description'          => 'Afbeeldingen ophalen uit de gekoppelde Dropbox.',
            'hosts'                => ['dropbox.com', 'dropboxapi.com'],
            'paths'                => [],
            'expected_every_hours' => null,
        ],
        'photoroom' => [
            'label'                => 'Photoroom',
            'description'          => 'Achtergronden van productfoto\'s bewerken.',
            'hosts'                => ['photoroom.com'],
            'paths'                => [],
            'expected_every_hours' => null,
        ],
        'openai' => [
            'label'                => 'OpenAI',
            'description'          => 'AI-teksten en Magic AI.',
            'hosts'                => ['openai.com'],
            'paths'                => [],
            'expected_every_hours' => null,
        ],
        'gemini' => [
            'label'                => 'Google Gemini',
            'description'          => 'AI-teksten.',
            'hosts'                => ['googleapis.com'],
            'paths'                => [],
            'expected_every_hours' => null,
        ],
        'overig' => [
            'label'                => 'Overig',
            'description'          => 'Uitgaande verzoeken die bij geen van de systemen hierboven horen.',
            'hosts'                => [],
            'paths'                => [],
            'expected_every_hours' => null,
        ],
    ],
];
