<?php

return [
    'base_url'  => env('BRINKER_BASE_URL', 'https://www.brinker.nl'),
    'api_key'   => env('BRINKER_API_KEY'),
    'page_size' => (int) env('BRINKER_PAGE_SIZE', 1000),
];
