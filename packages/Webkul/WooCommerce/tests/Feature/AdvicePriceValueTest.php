<?php

use Webkul\WooCommerce\Helpers\Exporters\Product\Exporter;

/**
 * Call the exporter's protected advicePriceValue() without its
 * dependency-heavy constructor.
 *
 * @param  array<string, mixed>  $common
 */
function advicePriceValue(array $common): string
{
    $exporter = (new ReflectionClass(Exporter::class))->newInstanceWithoutConstructor();
    $exporter->currency = 'EUR';

    return (new ReflectionMethod($exporter, 'advicePriceValue'))->invoke($exporter, ['values' => ['common' => $common]]);
}

it('sends the adviesverkoopprijs as a plain decimal', function (mixed $price, string $expected) {
    expect(advicePriceValue(['adviesverkoopprijs' => ['EUR' => $price]]))->toBe($expected);
})->with([
    'string'    => ['429', '429.00'],
    'thousands' => [1249.5, '1249.50'],
]);

it('sends an empty value when there is none, so the shop drops the old one', function (array $common) {
    expect(advicePriceValue($common))->toBe('');
})->with([
    'missing' => [[]],
    'null'    => [['adviesverkoopprijs' => ['EUR' => null]]],
    'empty'   => [['adviesverkoopprijs' => ['EUR' => '']]],
    'zero'    => [['adviesverkoopprijs' => ['EUR' => '0']]],
]);
