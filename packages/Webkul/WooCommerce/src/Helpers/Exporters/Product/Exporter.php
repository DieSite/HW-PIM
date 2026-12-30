<?php

namespace Webkul\WooCommerce\Helpers\Exporters\Product;

use App\Enums\ProductKind;
use App\Exceptions\ProductHasNoImagesException;
use App\Models\Product;
use App\Services\AfwerkingOptieService;
use App\Services\AndereVormenLinker;
use App\Services\DefaultProductImage;
use App\Services\DeliveryTimeService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Sentry\Severity;
use Sentry\State\Scope;
use Webkul\Attribute\Repositories\AttributeRepository;
use Webkul\DataTransfer\Contracts\JobTrackBatch as JobTrackBatchContract;
use Webkul\DataTransfer\Helpers\Export as ExportHelper;
use Webkul\DataTransfer\Helpers\Exporters\AbstractExporter;
use Webkul\DataTransfer\Jobs\Export\File\FlatItemBuffer as FileExportFileBuffer;
use Webkul\DataTransfer\Repositories\JobTrackBatchRepository;
use Webkul\DataTransfer\Services\JobLogger;
use Webkul\Product\Repositories\ProductRepository;
use Webkul\WooCommerce\DTO\ProductBatch;
use Webkul\WooCommerce\Repositories\AttributeMappingRepository;
use Webkul\WooCommerce\Repositories\CredentialRepository;
use Webkul\WooCommerce\Repositories\DataTransferMappingRepository;
use Webkul\WooCommerce\Services\WooCommerceService;
use Webkul\WooCommerce\Traits\DataTransferMappingTrait;
use Webkul\WooCommerce\Traits\RestApiRequestTrait;

use function Sentry\captureMessage;

class Exporter extends AbstractExporter
{
    use DataTransferMappingTrait;
    use RestApiRequestTrait;

    public const BATCH_SIZE = 100;

    const VOORRAAD_TAG_ID = 1392;

    const UITVERKOOP_TAG_ID = 1582;

    /**
     * unopim entity name.
     *
     * @var string
     */
    public const ACTION_ADD = 'addProduct';

    public const ACTION_UPDATE = 'updateProduct';

    public const UNOPIM_ENTITY_NAME = 'product';

    public const UNOPIM_ATTRIBUTE_ENTITY = 'attribute';

    public const UNOPIM_CATEGORY_ENTITY = 'category';

    public const ATTRIBUTE_OPTION_ENTITY_NAME = 'option';

    public const CODE_ALREADY_EXIST = 'product_invalid_sku';

    public const TERM_ALREADY_EXIST = 'term_exists';

    public const CODE_DUPLICATE_EXIST = 'duplicate_term_slug';

    public const CODE_NOT_EXIST = 'woocommerce_rest_term_invalid';

    public const CODE_DELETED_VARIATION = 'woocommerce_rest_product_variation_invalid_id';

    public const CODE_INAVLID_IMAGE_ID = 'woocommerce_product_invalid_image_id';

    public const RELATED_INDEX = null;

    public const ACTION_GET = 'getAllProduct';

    public const ACTION_ADD_VARIATION = 'addVariation';

    public const ACTION_UPDATE_VARIATION = 'updateVariation';

    public const DEFAULTS_SECTION = 'woocommerce_connector_defaults';

    public const OTHER_MAPPINGS_SECTION = 'woocommerce_other_mappings';

    public const ACTION_GET_SYSTEM_STATUS = 'getSystemStatus';

    public const WPML_CODE_ALREADY_EXIST = 'Failed! SKU already exists.';

    public const WPML_GET_DATA = 'getWpmlProduct';

    public const WPML_INVALID_CODE = 'Failed! Product id not exists.';

    public const ADD_MEDIA = 'addMedia';

    public const GET_ACTION_ACF_FIELD = 'getACFField';

    public const ACTION_FROM = 'wordpress';

    /** The PIM attribute and the shop's variation meta key alike. */
    public const ADVICE_PRICE_META_KEY = 'adviesverkoopprijs';

    public ?array $credential = null;

    public string $channel = '';

    public string $currency = '';

    public string $locale = '';

    /*
     * For exporting file
     */
    protected bool $exportsFile = false;

    protected array $mappingFields = [];

    protected array $customAttributes = [];

    protected bool $mediaExport = false;

    protected array $mainAttributes = [
        'sku',
        'name',
    ];

    protected array $defaultValues = [];

    protected array $mediaMappings = [];

    protected array $imageAttributeCodes = [];

    protected array $selectAttributeCodes = [];

    protected array $multiSelectVariation = [];

    protected array $booleanVariation = [];

    protected bool $enableSelect = false;

    protected mixed $id = null;

    protected array $attributes = [];

    protected array $wrapper = [
        'Length'                => 'dimensions',
        'width'                 => 'dimensions',
        'height'                => 'dimensions',
        '_bol_ean'              => 'meta_data',
        '_expected_week'        => 'meta_data',
        'maximale_breedte'      => 'meta_data',
        'maximale_lengte'       => 'meta_data',
        'maximale_diagonaal'    => 'meta_data',
        'prijs_per_m'           => 'meta_data',
        'sale_prijs_per_m'      => 'meta_data',
        'prijs_rond_per_m'      => 'meta_data',
        'sale_prijs_rond_per_m' => 'meta_data',
        '_yoast_wpseo_title'    => 'meta_data',
        '_yoast_wpseo_metadesc' => 'meta_data',
    ];

    /**
     * Wrapped fields whose value must reach WooCommerce as plain text.
     *
     * The SEO title and meta description are maintained in a rich-text editor,
     * so the PIM stores them wrapped in markup. A search engine shows them as
     * plain text, so the markup has to go before the value is sent rather than
     * after it is stored.
     *
     * @var array<int, string>
     */
    protected array $plainTextMetaFields = [
        '_yoast_wpseo_title',
        '_yoast_wpseo_metadesc',
    ];

    /**
     * Create a new instance of the exporter.
     */
    public function __construct(
        protected JobTrackBatchRepository $exportBatchRepository,
        protected FileExportFileBuffer $exportFileBuffer,
        protected DataTransferMappingRepository $dataTransferMappingRepository,
        protected AttributeRepository $attributeRepository,
        protected CredentialRepository $credentialRepository,
        protected WooCommerceService $connectorService,
        protected AttributeMappingRepository $attributeMappingRepository,
        protected ProductRepository $productRepository
    ) {
        parent::__construct($exportBatchRepository, $exportFileBuffer);
        $this->setLogger(JobLogger::make("UpdateExport-$this->id"));
        $this->initAttributes();
    }

    /**
     * Initializes the data for the export process.
     *
     * @return void
     */
    public function initialize()
    {
        $this->initCredential();
        $this->locale = $this->jobFilters['locale'];
        $this->channel = $this->jobFilters['channel'];
        $this->currency = $this->jobFilters['currency'];
        $this->mediaExport = $this->jobFilters['with_media'] == 1 ? true : false;
        $this->id = $this->credential?->id;
    }

    public function setMediaExport(bool $value): void
    {
        $this->mediaExport = $value;
    }

    /**
     * Start the export process
     */
    public function exportBatch(JobTrackBatchContract $batch, $filePath): bool
    {
        $this->initialize();

        $this->exportProduct($batch);

        /**
         * Update export batch process state summary
         */
        $this->updateBatchState($batch->id, ExportHelper::STATE_PROCESSED);

        return true;
    }

    public function exportProduct(JobTrackBatchContract $batch): void
    {
        $this->initMappingsAndAttribute();
        $allProducts = $this->getProductBatches($batch->data);

        foreach ($allProducts as $item) {
            $this->exportModelsAndProducts($item);

            $this->createdItemsCount++;
        }
    }

    public function initMappingsAndAttribute(): void
    {
        /* InitializeMapping */
        $extras = $this->credential['extras'] ?? [];
        $this->mappingFields = $extras['settings'] ?? [];
        $this->defaultValues = $extras['defaults'] ?? [];
        $this->customAttributes = $extras['custom_field'] ?? [];
        $this->mediaMappings = $extras['media'] ?? [];
        $this->enableSelect = ($this->credential['extras']['enableSelect'] ?? 0) == 1;

        /* Find attributeCodes using attributetypes */
        $this->imageAttributeCodes = $this->getAttributeCodesFromType('asset');
        $this->selectAttributeCodes = $this->getAttributeCodesFromType('select');
        $this->multiSelectVariation = $this->getAttributeCodesFromType('multiselect');
        $this->booleanVariation = $this->getAttributeCodesFromType('boolean');
    }

    public function formatData(ProductBatch $batch): array
    {
        $item = $batch->toArray();

        if (! empty($item['variants'])) {
            $item['variants'] = $this->enabledVariants($item['variants']);
        }

        $formatted = [
            'name'        => $item['code'],
            'slug'        => $item['code'],
            'sku'         => $item['code'],
            'status'      => ! empty($item['status']) ? ($item['status'] === 1 ? 'publish' : 'draft') : 'draft',
            'type'        => $item['type'],
            'description' => ! empty($item['description']) ? $item['description'] : '',
        ];

        $values = $item['values'];

        $attributes = $this->formatAttributes($values);

        $duplicateAttributes = $attributes;

        /* main attributes */
        foreach ($this->mappingFields as $name => $field) {
            if (is_array($duplicateAttributes) && array_key_exists($field, $duplicateAttributes)) {
                if (! empty($this->wrapper[$name])) {
                    $value = is_array($duplicateAttributes[$field]) ? Arr::first($duplicateAttributes[$field]) : $duplicateAttributes[$field];
                    $value = $this->prepareMetaValue($name, $value);
                    if ($this->wrapper[$name] === 'meta_data') {
                        $formatted[$this->wrapper[$name]][] = ['key' => strtolower($name), 'value' => $value];
                    } else {
                        $formatted[$this->wrapper[$name]][strtolower($name)] = $value;
                    }

                } else {
                    $attribute = $this->attributes[$field] ?? [];
                    if ($attribute['type'] == 'price') {
                        $formatted[$name] = number_format($duplicateAttributes[$field][$this->currency], 2);
                    } else {
                        $formatted[$name] = $duplicateAttributes[$field];
                    }
                    $this->addDependentField($formatted, $name, $duplicateAttributes[$field]);
                }
                unset($attributes[$field]);
            }
        }

        /* default values */
        if (isset($this->defaultValues) && ! empty($this->defaultValues)) {
            foreach ($this->defaultValues as $name => $value) {
                if ($value !== '') {
                    if (! empty($this->wrapper[$name])) {
                        $formatted[$this->wrapper[$name]][strtolower($name)] = $value;
                    } else {
                        $formatted[$name] = $value;
                        $this->addDependentField($formatted, $name, $value);
                    }
                }
            }
        }

        $formatted['virtual'] = false;

        /* categories */
        $categories = collect($attributes['categories'] ?? [])->reject(fn ($code) => strtolower($code) === 'uncategorized')->map(function ($code) {

            $categoryMapping = $this->getDataTransferMapping($code, self::UNOPIM_CATEGORY_ENTITY);

            return ! empty($categoryMapping[0]['externalId']) ? ['id' => $categoryMapping[0]['externalId']] : null;
        })->filter()->values()->toArray();

        unset($attributes['categories']);

        $formatted['categories'] = $categories;

        $imagesToExport = array_intersect($this->mediaMappings, $this->imageAttributeCodes);

        Log::debug('1 FORMATTED', ['formatted' => $formatted]);
        Log::debug('1 ATTRIBUTES', ['attributes' => $attributes]);

        $this->formatAdditionalData($formatted, $attributes, $imagesToExport, $item);

        if (! isset($formatted['parent_id']) && empty($formatted['images'])) {
            $this->addDefaultImage($formatted, $item['code']);
        }

        $voorraadEurogros = $item['values']['common']['voorraad_eurogros'] ?? 0;
        $voorraadDeMunk = $item['values']['common']['voorraad_5_korting_handmatig'] ?? 0;
        $voorraadBrinker = $item['values']['common']['voorraad_brinker'] ?? 0;
        $voorraadHW = $item['values']['common']['voorraad_hw_5_korting'] ?? 0;
        $uitverkoop = $item['values']['common']['uitverkoop_15_korting'] ?? 0;

        $formatted['manage_stock'] = true;
        $formatted['stock_quantity'] = $voorraadEurogros + $voorraadDeMunk + $voorraadBrinker + $voorraadHW;
        $formatted['stock_status'] = $formatted['stock_quantity'] > 0 ? 'instock' : 'onbackorder';
        $formatted['backorders'] = 'yes';

        if (isset($item['parent_id'])) {
            $formatted['parent_id'] = $item['parent_id'];
            $afhaalkorting = (int) core()->getConfigData('general.discounts.settings.afhaalkorting');
            $regularPrice = $formatted['regular_price'];
            $regularPrice = str_replace(',', '', $regularPrice);
            $regularPrice = (float) $regularPrice;
            $discounted = $regularPrice / 100 * (100 - $afhaalkorting);
            $discounted = round($discounted, 2);
            Log::debug('Afhaalkorting', ['afhaalkorting' => $afhaalkorting, 'regularPrice' => $regularPrice, 'original' => $formatted['regular_price']]);
            $meta = $formatted['meta_data'] ?? [];
            $meta[] = ['key' => 'is_hw_voorraad', 'value' => $uitverkoop > 0 ? 'yes' : 'no'];
            $meta[] = ['key' => 'afhaalkorting_price', 'value' => $discounted];
            $meta[] = ['key' => DeliveryTimeService::ATTRIBUTE, 'value' => (string) ($item['values']['common'][DeliveryTimeService::ATTRIBUTE] ?? '')];
            $meta[] = ['key' => self::ADVICE_PRICE_META_KEY, 'value' => $this->advicePriceValue($item)];
            $parent = Product::find($formatted['parent_id']);
            if (! is_array($parent->values)) {
                $values = json_decode($parent->values ?? '', true);
            } else {
                $values = $parent->values;
            }
            if (! empty($values['common']['afbeelding_zonder_logo'])) {
                $meta[] = ['key' => 'afbeelding_zonder_logo', 'value' => $this->generateImageUrl($values['common']['afbeelding_zonder_logo'])];
            } else {
                $meta[] = ['key' => 'afbeelding_zonder_logo', 'value' => $this->firstImageUrl($values['common']['afbeelding'] ?? null)];
            }
            $formatted['meta_data'] = $meta;
        } else {
            if (ProductKind::fromFamilyId($item['attribute_family_id'] ?? null) === ProductKind::Cushion) {
                $this->formatCushionVariationAttributes($formatted, $item);
            } else {
                $this->formatRugVariationAttributes($formatted, $item);
            }

            $tags = $this->getTags($item);
            if (! is_null($tags)) {
                $formatted['tags'] = $tags;
            }

            $formatted['upsell_ids'] = $this->getUpsellProducts($item);

            $meta = $formatted['meta_data'] ?? [];
            if (! empty($item['values']['common']['afbeelding_zonder_logo'])) {
                $meta[] = ['key' => 'afbeelding_zonder_logo', 'value' => $this->generateImageUrl($item['values']['common']['afbeelding_zonder_logo'])];
            } else {
                $meta[] = ['key' => 'afbeelding_zonder_logo', 'value' => $formatted['image'] ?? $formatted['images'][0] ?? ''];
            }

            /**
             * The finishing options (festonneren, banderen, ...) a maatwerk rug
             * offers, with their consumer rates. The surcharge itself is
             * computed by the shop, because it depends on the measurements the
             * customer enters. Parent only — like minimale-prijs, the
             * storefront reads it off the parent product.
             *
             * Always sent: WooCommerce keeps a meta key the request leaves out,
             * so a rug that no longer qualifies (wool, brand, override "nee")
             * gets an empty value, which the shop reads as "no options".
             */
            $afwerkingen = app(AfwerkingOptieService::class)->payloadVoorItem($item);

            $meta[] = [
                'key'   => 'afwerkingsopties',
                'value' => is_null($afwerkingen) ? '' : json_encode($afwerkingen, JSON_UNESCAPED_UNICODE),
            ];

            /**
             * The same rug in its other shapes (andere_vormen), as comma
             * separated SKUs the shop looks up itself: the product page links
             * the round and the rectangular version to each other. Always
             * sent: WooCommerce keeps a meta key the request leaves out, so an
             * unlinked rug gets an empty value.
             */
            $meta[] = ['key' => AndereVormenLinker::SHOP_META_KEY, 'value' => AndereVormenLinker::shopValue($item)];

            $formatted['meta_data'] = $meta;

            $formatted['menu_order'] = Arr::get($item, 'values.common.sorteer_volgorde', 0);
        }

        $foundMerk = false;
        foreach ($formatted['attributes'] as $attribute) {
            if ($attribute['id'] == '1') {
                $foundMerk = true;
                break;
            }
        }

        foreach ($formatted['attributes'] as &$attribute) {
            if (! isset($attribute['options'])) {
                continue;
            }
            foreach ($attribute['options'] as &$option) {
                $option = (string) $option;
            }
        }

        Log::debug('Formatted', ['formatted' => $formatted]);

        if (! $foundMerk && ! isset($item['parent_id'])) {
            \Sentry::configureScope(function (Scope $scope) use ($formatted) {
                $scope->setContext('formatted', $formatted);
            });
            captureMessage('Merk niet gevonden in formatted data', Severity::warning());
        }

        if (! isset($formatted['parent_id']) // Is parent product and has no images
            && (! isset($formatted['images'])
                || ! is_array($formatted['images'])
                || count($formatted['images']) < 1)) {
            throw new ProductHasNoImagesException($item['code']);
        }

        return $formatted;
    }

    public function formatVariation(array $item, array $superAttributes = []): array
    {
        $variantAttributes = ! empty($superAttributes) ? array_column($superAttributes, 'code') : [];
        $attributes = $this->formatAttributes($item['values']);

        $imagesToExport = array_intersect($this->mediaMappings, $this->imageAttributeCodes);

        $formatted = [
            'attributes' => [],
        ];
        if (isset($attributes['sku'])) {
            $formatted['sku'] = $attributes['sku'];
        }

        /* add possible variant fields */
        foreach (['regular_price', 'stock_quantity', 'weight', 'Length', 'width', 'height', 'backorders_allowed', 'description'] as $varField) {
            $fieldAlias = ! empty($this->mappingFields[$varField]) ? $this->mappingFields[$varField] : null;

            if ($fieldAlias && isset($attributes[$fieldAlias])) {
                if (! empty($this->wrapper[$varField])) {
                    $formatted[$this->wrapper[$varField]][strtolower($varField)] = (string) $attributes[$fieldAlias];
                } else {
                    $attribute = $this->attributes[$fieldAlias] ?? [];
                    if ($attribute['type'] == 'price') {
                        $formatted[$varField] = $attributes[$fieldAlias][$this->currency];
                    } else {
                        $formatted[$varField] = $attributes[$fieldAlias];
                    }
                    $this->addDependentField($formatted, $varField, $attributes[$fieldAlias]);
                }
            }
        }

        $priceArray = ['regular_price', 'sale_price', 'price'];

        foreach ($this->defaultValues as $name => $value) {
            if (! in_array($name, $variantAttributes)) {
                if ($value !== '') {
                    if (! empty($this->wrapper[$name])) {
                        $formatted[$this->wrapper[$name]][strtolower($name)] = $value;
                    } else {
                        if (in_array($name, $formatted) && ! in_array($name, $priceArray)) {
                            continue;
                        }
                        $formatted[$name] = $value;
                        $this->addDependentField($formatted, $name, $value);
                    }
                }
            }
        }

        foreach ($variantAttributes as $varAttribute) {
            if (is_array($attributes) && array_key_exists($varAttribute, $attributes)) {
                $attributeMapping = $this->getDataTransferMapping($varAttribute, self::UNOPIM_ATTRIBUTE_ENTITY);
                $attribute = $this->attributes[$varAttribute] ?? [];

                if ($attribute && $attribute['type'] == 'boolean') {
                    if ($attributes[$varAttribute] === true) {
                        $attributes[$varAttribute] = 'Yes';
                    } else {
                        $attributes[$varAttribute] = 'No';
                    }
                }

                if (! empty($attributeMapping[0]['externalId']) && ! empty($attributes[$varAttribute])) {
                    $optionValue = $attributes[$varAttribute];
                    $formatted['attributes'][] = [
                        'id'     => $attributeMapping[0]['externalId'],
                        'option' => (string) $optionValue,
                    ];
                }
            }
        }

        foreach ($attributes as $code => $value) {
            if ($this->mediaExport && in_array($code, $imagesToExport) && ! is_array($value)) {
                $image = $this->formatImageData($code, $value, $imagesToExport, $item['sku'], true);

                if ($image) {
                    $formatted['image'] = $image;
                    break;
                }
            }
        }

        /* to get items out of trash */
        $formatted['visible'] = $item['status'] === 1 ? true : false;

        /* get enable or disable variant */
        $formatted['status'] = $item['status'] === 1 ? 'publish' : 'private';

        return $formatted;
    }

    public function checkImagesExported(string $code, string $imageUrl): string|false
    {
        $imageName = $this->getImageName($imageUrl);
        $code = $code.'-'.$imageName;

        $imageMapping = $this->getDataTransferMapping($code, 'image');

        if (! $imageMapping) {
            return false;
        }

        return $imageMapping[0]['externalId'];
    }

    public function getImageName(string $imageurl): ?string
    {
        $getCode = explode('/', $imageurl);
        $getName = end($getCode);

        if ($getName) {
            return $getName;
        }

        return null;
    }

    /**
     * The variation attributes of a rug parent: maat and onderkleed vary per
     * variation, maatgroep is a filter-only attribute.
     *
     * @param  array<string, mixed>  $formatted
     * @param  array<string, mixed>  $item
     */
    protected function formatRugVariationAttributes(array &$formatted, array $item): void
    {
        $onderkleed = collect();
        $maat = collect();
        $maatgroep = collect();
        foreach (Arr::get($item, 'variants', []) as $variant) {
            $onderkleed->push(...Arr::wrap(Arr::get($variant, 'values.common.onderkleed', [])));
            $maat->push(...Arr::wrap(Arr::get($variant, 'values.common.maat', [])));
            $maatgroep->push(...Arr::wrap(Arr::get($variant, 'values.common.maatgroep', [])));
        }

        $attributeMappingMaat = $this->getDataTransferMapping('maat', self::UNOPIM_ATTRIBUTE_ENTITY);
        $formatted['attributes'][] = [
            'id'        => $attributeMappingMaat[0]['externalId'],
            'visible'   => true,
            'variation' => true,
            'options'   => $maat->unique()->toArray(),
        ];

        $attributeMappingOnderkleed = $this->getDataTransferMapping('onderkleed', self::UNOPIM_ATTRIBUTE_ENTITY);
        $formatted['attributes'][] = [
            'id'        => $attributeMappingOnderkleed[0]['externalId'],
            'visible'   => true,
            'variation' => true,
            'options'   => $onderkleed->unique()->sortDesc(SORT_NATURAL)->toArray(),
        ];

        $attributeMappingMaatgroep = $this->getDataTransferMapping('maatgroep', self::UNOPIM_ATTRIBUTE_ENTITY);
        $formatted['attributes'][] = [
            'id'        => $attributeMappingMaatgroep[0]['externalId'],
            'visible'   => true,
            'variation' => false,
            'options'   => $maatgroep->unique()->toArray(),
        ];

        $laagsteMinimalePrijs = $this->lowestMinimalePrijs(Arr::get($item, 'variants', []));

        if (! is_null($laagsteMinimalePrijs)) {
            $formatted['attributes'][] = [
                'id'        => 0,
                'name'      => 'minimale-prijs',
                'visible'   => false,
                'variation' => false,
                'options'   => [$laagsteMinimalePrijs],
            ];
        }

        $maat = $maat->sort(function ($a, $b) {
            // Controleer eerst of een van beide waarden numeriek is
            $aIsNumeric = is_numeric($a[0]);
            $bIsNumeric = is_numeric($b[0]);

            // Als een waarde numeriek is en de andere niet,
            // dan komt de niet-numerieke waarde eerst
            if ($aIsNumeric && ! $bIsNumeric) {
                return 1;
            }
            if (! $aIsNumeric && $bIsNumeric) {
                return -1;
            }

            // Als beide waarden van hetzelfde type zijn (beide numeriek of beide niet-numeriek)
            // dan gebruiken we een normale stringvergelijking
            return strcasecmp($a, $b);
        });

        $formatted['default_attributes'] = [
            ['id' => $attributeMappingMaat[0]['externalId'], 'option' => $maat->first()],
            ['id' => $attributeMappingOnderkleed[0]['externalId'], 'option' => $onderkleed->first()],
        ];
    }

    /**
     * The variation attributes of a cushion parent (config
     * `cushions.variation_attributes`): every option the enabled variants
     * use, with the first variation as the default selection.
     *
     * @param  array<string, mixed>  $formatted
     * @param  array<string, mixed>  $item
     */
    protected function formatCushionVariationAttributes(array &$formatted, array $item): void
    {
        $formatted['default_attributes'] = [];

        foreach ($this->variationAttributeCodes($item) as $code) {
            $mapping = $this->getDataTransferMapping($code, self::UNOPIM_ATTRIBUTE_ENTITY);

            if (empty($mapping[0]['externalId'])) {
                Log::warning('Kussen-variatieattribuut heeft geen WooCommerce-mapping', ['attribute' => $code, 'sku' => $item['sku'] ?? null]);

                continue;
            }

            $options = collect(Arr::get($item, 'variants', []))
                ->map(fn ($variant) => Arr::get($variant, "values.common.{$code}"))
                ->filter(fn ($value) => is_string($value) && $value !== '')
                ->unique()
                ->values();

            if ($options->isEmpty()) {
                continue;
            }

            $formatted['attributes'][] = [
                'id'        => $mapping[0]['externalId'],
                'visible'   => true,
                'variation' => true,
                'options'   => $options->all(),
            ];

            $formatted['default_attributes'][] = ['id' => $mapping[0]['externalId'], 'option' => $options->first()];
        }
    }

    /**
     * The attributes that make up a variation of this product in the shop.
     *
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    protected function variationAttributeCodes(array $item): array
    {
        return ProductKind::fromFamilyId($item['attribute_family_id'] ?? null) === ProductKind::Cushion
            ? array_values((array) config('cushions.variation_attributes', []))
            : ['maat', 'onderkleed'];
    }

    /**
     * Load all attributes to use later
     */
    protected function initAttributes(): void
    {
        $this->attributes = collect($this->attributeRepository->get(['code', 'type']))->keyBy('code')->toArray();
    }

    /**
     * {@inheritdoc}
     */

    /**
     * {@inheritdoc}
     */
    protected function getResults()
    {
        $filters = $this->getFilters();

        $sku = $filters['productSKU'] ?? null;

        $query = $this->source->whereNull('parent_id');

        if (! empty($sku)) {
            $query->whereIn('sku', explode(',', $sku));
        }

        return $query->get('sku')->getIterator();
    }

    protected function getProductBatches(array $batchData): array
    {
        $allProducts = [];
        $skus = array_column($batchData, 'sku');

        $allProducts = $this->productRepository
            ->with(['attribute_family', 'parent', 'super_attributes', 'variants'])
            ->whereIn('sku', $skus)
            ->get()
            ->toArray();

        return $allProducts;
    }

    protected function exportModelsAndProducts(array $item): void
    {
        $batch = ProductBatch::fromProductArray($item);
        $mapping = $this->getDataTransferMapping($batch->code) ?? null;
        $formattedData = $this->formatData($batch);

        if (empty($mapping)) {
            $result = $this->connectorService->requestApiAction(
                self::ACTION_ADD,
                $formattedData,
                ['credential' => $this->id]
            );
            $reResult = $this->handleAfterApiRequest($item, $result);
        } else {
            $result = $this->connectorService->requestApiAction(
                self::ACTION_UPDATE,
                $formattedData,
                ['credential' => $this->id, 'id' => $mapping[0]['externalId']]
            );

            $reResult = $this->handleAfterApiRequest($item, $result, null, $mapping);
        }

        $this->exportVariants($item, $reResult);
    }

    protected function exportVariants(array $item, ?array $reResult): void
    {
        $varResult = null;
        if (! empty($reResult) && ! empty($item['variants']) && ! empty($reResult['id']) && ! empty($item['super_attributes'])) {
            foreach ($item['variants'] as $varItem) {
                $formattedVariation = $this->formatVariation($varItem, $item['super_attributes']);
                $mapping = $this->getDataTransferMapping($varItem['sku'], self::UNOPIM_ENTITY_NAME);

                if (! $mapping) {
                    $this->reMappingExistingProductVariations($reResult['id'], $this->id);

                    $mapping = $this->getDataTransferMapping($varItem['sku'], self::UNOPIM_ENTITY_NAME);
                }

                if ($mapping) {
                    $varResult = $this->connectorService->requestApiAction(
                        self::ACTION_UPDATE_VARIATION,
                        $formattedVariation,
                        [
                            'product'    => $reResult['id'],
                            'id'         => $mapping[0]['externalId'],
                            'credential' => $this->id,
                        ]
                    );

                    $this->updateDataTransferMappingByCode($varItem['sku'], $mapping[0]);
                }

                if (empty($mapping)) {
                    $varResult = $this->connectorService->requestApiAction(
                        self::ACTION_ADD_VARIATION,
                        $formattedVariation,
                        ['product' => $reResult['id'], 'credential' => $this->id]
                    );

                    $this->createDataTransferMapping($varItem['sku'], $varResult['id'], $reResult['id'], self::UNOPIM_ENTITY_NAME);
                }

                $this->createVariantImageMapping($varItem['sku'], $varResult);
            }
        }
    }

    protected function createVariantImageMapping(string $itemCode, ?array $result): void
    {
        $image = ! empty($result['image']) ? $result['image'] : null;

        if ($image) {
            $imageId = ! empty($image['id']) ? $image['id'] : null;
            $name = $image['yt'] ?? $image['name'];

            if ($imageId) {
                $code = $itemCode.'-'.$name;
                $imageMapping = $this->getDataTransferMapping($code, 'image');

                if ($imageMapping) {
                    $this->updateDataTransferMappingByCode($code, $imageMapping[0]);
                } else {
                    $this->createDataTransferMapping($code, $imageId, null, 'image');
                }
            }
        }
    }

    protected function reMappingExistingProductVariations(mixed $productId, mixed $credentialId): void
    {
        $exisitingProductVariations = $this->connectorService->requestApiAction(
            'getVariation',
            null,
            ['product' => $productId, 'credential' => $credentialId]
        );

        if (isset($exisitingProductVariations['code']) && $exisitingProductVariations['code'] === 200) {
            foreach ($exisitingProductVariations as $productVariation) {
                if (! isset($productVariation['id'])) {
                    continue;
                }

                $externalId = $productVariation['id'];
                $identifier = $productVariation['sku'];

                $mapping = $this->getDataTransferMapping($identifier, self::UNOPIM_ENTITY_NAME);

                if ($mapping) {
                    $this->updateDataTransferMappingByCode($identifier, $mapping[0]);
                } else {
                    $this->createDataTransferMapping($identifier, $externalId);
                }
            }
        }
    }

    /**
     * The variants the parent offers in the shop. A disabled variant is
     * deleted from WooCommerce, so its size, price and stock must not reach
     * the parent either. When none is enabled all of them are kept, because a
     * parent without options fails on its default attributes.
     *
     * @param  array<int, array<string, mixed>>  $variants
     * @return array<int, array<string, mixed>>
     */
    protected function enabledVariants(array $variants): array
    {
        $enabled = array_values(array_filter($variants, fn (array $variant): bool => (int) ($variant['status'] ?? 0) === 1));

        return $enabled === [] ? $variants : $enabled;
    }

    /**
     * Resolve the lowest non-empty minimale_prijs across a parent's variants,
     * formatted for WooCommerce, or null when no variant carries one. Exposed
     * on the parent as the custom `minimale-prijs` product attribute so the
     * storefront can read it via get_attribute('minimale-prijs').
     *
     * @param  array<int, array<string, mixed>>  $variants
     */
    protected function lowestMinimalePrijs(array $variants): ?string
    {
        $lowest = collect($variants)
            ->map(fn ($variant) => Arr::get($variant, 'values.common.minimale_prijs.'.$this->currency))
            ->filter(fn ($value): bool => $value !== null && $value !== '')
            ->map(fn ($value): float => (float) $value)
            ->min();

        return is_null($lowest) ? null : number_format($lowest, 2, '.', '');
    }

    protected function formatAdditionalData(array &$formatted, array $attributes, array $imagesToExport, array $item): void
    {
        $customAttrs = [];
        $imageAttrs = [];
        $priceArray = ['regular_price', 'sale_price', 'price'];

        Log::debug('Formatted START', $formatted);
        Log::debug('Formatted Attributes', $attributes);

        foreach ($attributes as $code => $value) {
            $attribute = $this->attributes[$code] ?? [];

            if ($attribute && $attribute['type'] == 'price' && ! in_array($code, $priceArray)) {
                $value = $value[$this->currency];
            }

            if (is_null($value)) {
                continue;
            }

            if ($attribute && $attribute['type'] == 'boolean') {
                if ($value === true) {
                    $value = 'Yes';
                } else {
                    $value = 'No';
                }
            }

            if (in_array($code, $imagesToExport) && is_array($value)) {
                $value = implode(',', $value);
            }

            if ($this->mediaExport && in_array($code, $imagesToExport)) {
                if (strlen($value) > 0) {
                    $formattedImageData = $this->formatImageData($code, $value, $imagesToExport, $item['code']);
                    foreach ($formattedImageData as $image) {
                        $imageAttrs[] = $image;
                    }
                }
            } else {
                if (! in_array($code, $this->mainAttributes)) {
                    $attributeMapping = $this->getDataTransferMapping($code, self::UNOPIM_ATTRIBUTE_ENTITY);
                    if (isset($this->customAttributes)) {
                        if (! in_array($code, $this->selectAttributeCodes) && ! in_array($code, $this->multiSelectVariation) && ! in_array($code, $this->booleanVariation)) {
                            if (in_array($code, $this->customAttributes)) {

                                if (isset($item['parent_id']) && in_array($code, $this->variationAttributeCodes($item))) {
                                    $customAttrs[] = [
                                        'id'     => $attributeMapping[0]['externalId'],
                                        'option' => $value,
                                    ];

                                    continue;
                                }

                                Log::debug('Value: {value} with attribute {attribute}', ['code' => $code, 'value' => $value, 'attribute' => $attribute]);
                                $optionValueMapping = $this->getDataTransferMapping($value, self::ATTRIBUTE_OPTION_ENTITY_NAME);

                                if (! $optionValueMapping) {
                                    $this->createOptions($code, $value, $this->locale, self::ATTRIBUTE_OPTION_ENTITY_NAME);
                                    $optionValueMapping = $this->getDataTransferMapping($value, self::ATTRIBUTE_OPTION_ENTITY_NAME);
                                }

                                if ($attributeMapping && $optionValueMapping) {
                                    if ($code === 'kleuren' || $code === 'materiaal' || $code === 'merk') {
                                        if (str_contains($value, '|')) {
                                            $value = explode('|', $value);
                                        } else {
                                            $value = explode(', ', $value);
                                        }
                                    }
                                    $customAttr = [
                                        'id'        => $attributeMapping[0]['externalId'],
                                        'visible'   => true,
                                        'variation' => false,
                                        'options'   => is_array($value) ? $value : [$value],
                                    ];

                                    $customAttrs[] = $customAttr;

                                    continue;
                                }
                            }
                        }
                    }

                    if (! $this->enableSelect) {
                        if (isset($attributeMapping) && ! empty($attributeMapping)) {
                            if (! in_array($attributeMapping[0]['code'], $this->selectAttributeCodes) && ! in_array($attributeMapping[0]['code'], $this->multiSelectVariation) && ! in_array($attributeMapping[0]['code'], $this->booleanVariation)) {
                                $attributeMapping = [];
                            }
                        }
                    }

                    if (! empty($attributeMapping[0]['externalId'])) {
                        $variantAttributes = []; // Super attributes disabled
                        $variation = ! empty($variantAttributes) && in_array($code, $variantAttributes);

                        if (isset($item['parent_id']) && in_array($code, $this->variationAttributeCodes($item))) {
                            $customAttrs[] = [
                                'id'     => $attributeMapping[0]['externalId'],
                                'option' => $value,
                            ];

                            continue;
                        }

                        $customAttr = [
                            'id'        => $attributeMapping[0]['externalId'],
                            'visible'   => true,
                            'variation' => $variation,
                        ];

                        if ($variation) {
                            $options = $this->connectorService->getOptionsByAttribute($code, $this->locale);

                            $customAttr['options'] = $options;
                            $customAttr['visible'] = false;
                        } else {
                            if (in_array($code, $this->customAttributes)) {
                                $customAttr['options'] = is_array($value) ? $value : [$value];
                            }
                        }

                        $customAttrs[] = $customAttr;
                    }
                }
            }
        }

        $formatted['attributes'] = $customAttrs;

        if ($imageAttrs) {
            $formatted['images'] = $imageAttrs;
        }

        Log::debug('Formatted END', ['formatted' => $formatted]);
    }

    protected function formatImageData(string $code, string $value, array $imagesToExport, string $itemCode, bool $isVariant = false): array
    {
        $getKey = array_search($code, $imagesToExport);

        $imageValues = str_contains($value, ',') ? explode(',', $value) : [$value];

        $images = [];
        foreach ($imageValues as $value) {
            $imageUrl = $this->generateImageUrl($value);

            if (! $imageUrl) {
                continue;
            }

            $imageId = $this->checkImagesExported($itemCode, $imageUrl);

            if ($isVariant) {
                $images[] = $imageId ? ['id' => $imageId] : ['src' => $imageUrl, 'name' => $this->getImageName($imageUrl)];
            }

            $images[] = $imageId
                ? ['id' => $imageId, 'position' => $getKey]
                : ['src' => $imageUrl, 'name' => $this->getImageName($imageUrl), 'position' => $getKey];
        }

        return $images;
    }

    protected function addDependentField(array &$formatted, string $key, mixed $value): void
    {
        switch ($key) {
            case 'stock_quantity':
                $formatted['stock_quantity'] = (int) $formatted['stock_quantity'];
                $formatted['manage_stock'] = true;
                $formatted['in_stock'] = (bool) $value;
                break;
            case 'reviews_allowed':
            case 'featured':
                $formatted[$key] = (bool) $value;
                break;
            case 'backorders_allowed':
                $formatted['backorders'] = ((bool) $formatted['backorders_allowed']) ? 'yes' : 'no';
                unset($formatted['backorders_allowed']);
                break;
        }
    }

    protected function formatAttributes(array $attributes): array
    {
        $attributeData = [];
        $sections = ['common', 'locale_specific', 'channel_specific', 'channel_locale_specific'];
        foreach ($attributes as $fieldType => $fieldData) {
            if (! in_array($fieldType, $sections)) {
                $attributeData[$fieldType] = $fieldData;

                continue;
            }

            switch ($fieldType) {
                case 'locale_specific':
                    $attributeData += $fieldData[$this->locale] ?? [];
                    break;

                case 'channel_specific':
                    $attributeData += $fieldData[$this->channel] ?? [];
                    break;

                case 'channel_locale_specific':
                    $attributeData += $fieldData[$this->channel][$this->locale] ?? [];
                    break;

                default:
                    $attributeData += $fieldData;
            }
        }

        return $attributeData;
    }

    /**
     * Casts a wrapped field's value to the string WooCommerce receives,
     * flattening it to plain text for the fields that need it.
     */
    protected function prepareMetaValue(string $name, mixed $value): string
    {
        $value = (string) $value;

        if (! in_array($name, $this->plainTextMetaFields, true)) {
            return $value;
        }

        $value = strip_tags($value);
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('/\s+/u', ' ', $value);

        return trim((string) $value);
    }

    /**
     * The adviesverkoopprijs of a variant, which the shop shows struck through
     * next to our own price. Always sent: WooCommerce keeps a meta key the
     * request leaves out, so a variant without one gets an empty value.
     */
    protected function advicePriceValue(array $item): string
    {
        $price = $item['values']['common'][self::ADVICE_PRICE_META_KEY][$this->currency] ?? null;

        return is_numeric($price) && $price > 0 ? number_format((float) $price, 2, '.', '') : '';
    }

    protected function getAttributeCodesFromType(string $type): array
    {
        return collect($this->attributes)->where('type', $type)->pluck('code')->toArray();
    }

    /**
     * A parent product without images gets the admin-configured
     * "geen afbeelding beschikbaar" image, so it can still be synced.
     */
    protected function addDefaultImage(array &$formatted, string $itemCode): void
    {
        $imageUrl = app(DefaultProductImage::class)->url();

        if (! $imageUrl) {
            return;
        }

        $imageId = $this->checkImagesExported($itemCode, $imageUrl);

        $formatted['images'] = [
            $imageId
                ? ['id' => $imageId, 'position' => 0]
                : ['src' => $imageUrl, 'name' => $this->getImageName($imageUrl), 'position' => 0],
        ];
    }

    /**
     * URL of the first image in an image attribute value (comma separated
     * asset ids, or an array of them), or '' when it holds none. A parent
     * without images must not stop its variants from syncing: an empty id
     * reaches S3 as an empty object key, which the SDK rejects.
     */
    protected function firstImageUrl(mixed $images): string
    {
        $first = collect(is_string($images) ? explode(',', $images) : Arr::wrap($images))
            ->map(fn (mixed $image): string => trim((string) $image))
            ->first(fn (string $image): bool => $image !== '');

        return is_null($first) ? '' : $this->generateImageUrl($first);
    }

    /**
     * Public URL of a DAM asset id or storage path, or '' for a blank one:
     * S3 rejects an empty object key, so it must never reach the disk.
     */
    protected function generateImageUrl(string $image): string
    {
        $image = trim($image);

        if ($image === '') {
            return '';
        }

        $damAsset = \DB::table('dam_assets')->where('id', $image)->first();

        if ($damAsset && ! empty($damAsset->path)) {
            $image = $damAsset->path;
        }

        return Storage::disk('private')->url($image);
    }

    private function getUpsellProducts(array $item): array
    {
        $crossSellProducts = [];

        foreach (Arr::get($item, 'values.associations.cross_sells', []) as $crossSellSku) {
            if ($crossSellSku === $item['sku']) {
                continue;
            }

            $crossSellItems = $this->connectorService->requestApiAction(
                'getProductWithSku',
                [],
                ['sku' => $crossSellSku]
            );

            $ids = collect($crossSellItems)->pluck('id')->reject(fn ($value) => is_null($value))->toArray();

            $crossSellProducts = array_merge($crossSellProducts, $ids);
        }

        return $crossSellProducts;
    }

    private function getTags(array $item): ?array
    {
        $isUitverkoop = false;
        $isVoorraadkorting = false;

        foreach (Arr::get($item, 'variants', []) as $variant) {
            $voorraadEurogros = $variant['values']['common']['voorraad_eurogros'] ?? 0;
            $voorraadDeMunk = $variant['values']['common']['voorraad_5_korting_handmatig'] ?? 0;
            $voorraadBrinker = $variant['values']['common']['voorraad_brinker'] ?? 0;
            $voorraadHW = $variant['values']['common']['voorraad_hw_5_korting'] ?? 0;

            $stock = $voorraadEurogros + $voorraadDeMunk + $voorraadBrinker + $voorraadHW;

            if ($stock > 0) {
                $isVoorraadkorting = true;

                if (isset($variant['values']['common']['uitverkoop_15_korting']) && $variant['values']['common']['uitverkoop_15_korting']) {
                    $isUitverkoop = true;
                    break;
                }
            }
        }

        if ($isUitverkoop && $isVoorraadkorting) {
            return [['id' => self::UITVERKOOP_TAG_ID], ['id' => self::VOORRAAD_TAG_ID]];
        } elseif ($isUitverkoop) {
            return [['id' => self::UITVERKOOP_TAG_ID]];
        } elseif ($isVoorraadkorting) {
            return [['id' => self::VOORRAAD_TAG_ID]];
        } else {
            return [];
        }
    }
}
