<?php

namespace FeedbackGeoFM\Services;

/**
 * Builds a cache-safe Schema.org Product/ProductGroup/Offer object from the current
 * plentyShop item document. The class deliberately has no PlentyONE
 * dependencies so it can be tested independently.
 */
class ProductSchemaBuilder
{
    /**
     * @param mixed $itemData
     * @param string $canonicalUrl
     * @param array $counts
     * @param array $reviews
     * @param string $sellerName
     * @param array $schemaOptions
     * @return array|null
     */
    public function build(
        $itemData,
        $canonicalUrl,
        array $counts = [],
        array $reviews = [],
        $sellerName = '',
        array $schemaOptions = []
    ) {
        $data = $this->toArray($itemData);
        if (empty($data)) {
            return null;
        }

        $name = $this->resolveProductName($data, $schemaOptions);

        $isVariationGroup = $this->isVariationGroup($data)
            || $this->toBool($this->option($schemaOptions, 'schemaForceProductGroup', false));
        $priceData = $this->resolvePrice($data);
        $currency = strtoupper(trim((string)$priceData['currency']));
        $price = $priceData['price'];

        if ($name === '') {
            return null;
        }

        // A non-salable parent variation is a product group, not a purchasable
        // offer. Price and currency are therefore only mandatory for concrete
        // products and variants.
        if (!$isVariationGroup && ($price === null || $price <= 0 || $currency === '')) {
            return null;
        }

        $canonicalUrl = trim((string)$canonicalUrl);
        $variationId = (int)$this->value($data, 'variation.id', 0);
        $itemId = (int)$this->value($data, 'item.id', 0);

        $groupId = $this->productGroupId($canonicalUrl, $itemId);
        $productId = $isVariationGroup
            ? $groupId
            : ($canonicalUrl !== ''
                ? rtrim($canonicalUrl, '/')
                    . ($variationId > 0 ? '#product-variation-' . $variationId : '#product')
                : ($variationId > 0 ? 'variation-' . $variationId : 'item-' . $itemId));

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => $isVariationGroup ? 'ProductGroup' : 'Product',
            '@id' => $productId,
            'name' => $name
        ];

        if ($canonicalUrl !== '') {
            $schema['url'] = $canonicalUrl;
        }

        $description = $this->firstText($data, [
            'texts.shortDescription',
            'texts.metaDescription',
            'texts.description'
        ]);
        if ($description !== '') {
            $schema['description'] = $description;
        }

        if ($isVariationGroup) {
            if ($itemId > 0) {
                $schema['productGroupID'] = (string)$itemId;
            }

            $variesBy = $this->resolveVariesBy($data, $schemaOptions);
            if (!empty($variesBy)) {
                $schema['variesBy'] = $variesBy;
            }

            $hasVariants = $this->resolveHasVariants(
                $schemaOptions,
                $canonicalUrl,
                $itemId,
                $sellerName,
                $name,
                $description,
                isset($schema['variesBy']) ? $schema['variesBy'] : []
            );
            if (!empty($hasVariants)) {
                $schema['hasVariant'] = $hasVariants;
            }
        } else {
            $sku = $this->firstRaw($data, [
                'variation.number',
                'variation.externalId'
            ]);
            if ($sku !== '') {
                $schema['sku'] = $sku;
            }

            if ($variationId > 0) {
                $schema['productID'] = (string)$variationId;
            } elseif ($itemId > 0) {
                $schema['productID'] = (string)$itemId;
            }

            if ($this->belongsToVariationGroup($data) && $itemId > 0) {
                $parentName = $this->cleanText($this->option(
                    $schemaOptions,
                    'schemaParentGroupName',
                    $name
                ));
                if ($parentName === '') {
                    $parentName = $name;
                }

                $schema['isVariantOf'] = [
                    '@type' => 'ProductGroup',
                    '@id' => $groupId,
                    'productGroupID' => (string)$itemId,
                    'name' => $parentName
                ];

                $parentDescription = $this->cleanText($this->option(
                    $schemaOptions,
                    'schemaParentGroupDescription',
                    ''
                ));
                if ($parentDescription !== '') {
                    $schema['isVariantOf']['description'] = $parentDescription;
                }

                $parentVariesBy = $this->toArray($this->option(
                    $schemaOptions,
                    'schemaParentGroupVariesBy',
                    []
                ));
                $variesBy = !empty($parentVariesBy)
                    ? $parentVariesBy
                    : $this->resolveVariesBy($data, $schemaOptions);
                if (!empty($variesBy)) {
                    $schema['isVariantOf']['variesBy'] = $variesBy;
                }
            }

            $variantProperties = $this->resolveVariantProperties($data);
            foreach ($variantProperties as $property => $value) {
                $schema[$property] = $value;
            }

            $variantLabel = $this->variantLabel($variantProperties);
            if ($variantLabel !== '') {
                $schema['name'] = $name . ' – ' . $variantLabel;
            }
        }

        $model = $this->firstText($data, ['variation.model']);
        if ($model !== '') {
            $schema['model'] = $model;
            $schema['mpn'] = $model;
        }

        // Shop-specific brand override is independent of the legal manufacturer.
        // Empty preserves the existing automatic mapping for mixed-brand shops.
        $brand = $this->cleanText($this->option(
            $schemaOptions,
            'schemaBrandName',
            ''
        ));
        if ($brand === '') {
            $brand = $this->firstText($data, [
                'item.manufacturer.externalName',
                'item.manufacturer.legalName',
                'item.manufacturer.name'
            ]);
        }
        if ($brand !== '') {
            $schema['brand'] = [
                '@type' => 'Brand',
                'name' => $brand
            ];
        }

        // The EU responsible person is a separate GPSR role and must not be
        // emitted as Product.manufacturer. An explicitly configured name wins
        // because PlentyONE installations often use the manufacturer record's
        // external name as the consumer-facing brand (for example Eclipse),
        // while the legal manufacturer shown in the product-safety block can
        // differ. Leaving the setting empty enables a safe data fallback.
        $manufacturer = $this->cleanText($this->option(
            $schemaOptions,
            'schemaManufacturerName',
            ''
        ));
        if ($manufacturer === '') {
            $manufacturer = $this->firstText($data, [
                'item.manufacturer.legalName',
                'item.manufacturer.externalName',
                'item.manufacturer.name'
            ]);
        }
        if ($manufacturer !== '') {
            $schema['manufacturer'] = [
                '@type' => 'Organization',
                'name' => $manufacturer
            ];
        }

        $category = $this->resolveCategory($data, $canonicalUrl);
        if ($category !== '') {
            $schema['category'] = $category;
        }

        $images = $this->resolveImages($data, $canonicalUrl);
        if (!empty($images)) {
            $schema['image'] = $images;
        }

        if (!$isVariationGroup) {
            $barcode = $this->resolveBarcode($data);
            if ($barcode !== null) {
                $schema[$barcode['property']] = $barcode['value'];
            }

            $offerIdSuffix = $variationId > 0 ? '-variation-' . $variationId : '';
            $offer = [
                '@type' => 'Offer',
                '@id' => ($canonicalUrl !== '' ? rtrim($canonicalUrl, '/') : $productId)
                    . '#offer'
                    . $offerIdSuffix,
                'price' => number_format((float)$price, 2, '.', ''),
                'priceCurrency' => $currency
            ];

            $availability = $this->resolveAvailability($data);
            if ($availability !== null) {
                $offer['availability'] = $availability;
            }

            $itemCondition = $this->resolveItemCondition($data);
            if ($itemCondition !== null) {
                $offer['itemCondition'] = $itemCondition;
            }

            if ($canonicalUrl !== '') {
                $offer['url'] = $canonicalUrl;
            }

            $seller = $this->buildSellerOrganization(
                $sellerName,
                $canonicalUrl,
                $schemaOptions
            );
            if ($seller !== null) {
                $offer['seller'] = $seller;
            }

            $shippingDetails = $this->resolveShippingDetails(
                $data,
                $currency,
                $schemaOptions
            );
            if ($shippingDetails !== null) {
                $offer['shippingDetails'] = $shippingDetails;
            }

            $schema['offers'] = $offer;
        }

        $ratingCount = isset($counts['ratingsCountTotal']) ? (int)$counts['ratingsCountTotal'] : 0;
        $ratingValue = isset($counts['averageValue']) ? (float)$counts['averageValue'] : 0.0;

        if ($ratingCount > 0 && $ratingValue > 0) {
            $schema['aggregateRating'] = [
                '@type' => 'AggregateRating',
                'ratingValue' => round($ratingValue, 2),
                'reviewCount' => $ratingCount,
                'bestRating' => 5,
                'worstRating' => 1
            ];
        }

        if (!empty($reviews)) {
            $schema['review'] = array_values($reviews);
        }

        $videoObject = $this->resolveVideoObject(
            $schemaOptions,
            $canonicalUrl,
            $name,
            $description
        );
        if ($videoObject !== null) {
            // A VideoObject is a CreativeWork about the Product. `subjectOf`
            // preserves the Product as the main entity while connecting the video.
            $schema['subjectOf'] = $videoObject;
        }

        return $schema;
    }

    /**
     * A PlentyONE parent variation can carry a display price while not being
     * purchasable itself. It must be represented as ProductGroup and must not
     * receive an Offer copied from that display price.
     *
     * @param array $data
     * @return bool
     */
    private function isVariationGroup(array $data)
    {
        $hasChildren = $this->toBool($this->value($data, 'filter.hasChildren', false))
            || $this->toBool($this->value($data, 'filter.hasActiveChildren', false));
        $isSalable = $this->value($data, 'filter.isSalable', null);

        return $hasChildren && $isSalable !== null && !$this->toBool($isSalable);
    }

    /**
     * Use an item-stable identifier shared by every variation URL.
     *
     * @param string $canonicalUrl
     * @param int $itemId
     * @return string
     */
    private function productGroupId($canonicalUrl, $itemId)
    {
        $origin = $this->originUrl($canonicalUrl);
        if ($origin !== '' && $itemId > 0) {
            return rtrim($origin, '/') . '/#product-group-' . $itemId;
        }

        return 'product-group-' . $itemId;
    }

    /**
     * Detect concrete variants without inventing a relationship for ordinary
     * single-variation products.
     *
     * @param array $data
     * @return bool
     */
    private function belongsToVariationGroup(array $data)
    {
        if ($this->isVariationGroup($data)) {
            return false;
        }

        $salableVariationCount = (int)$this->value($data, 'item.salableVariationCount', 0);
        if ($salableVariationCount > 1) {
            return true;
        }

        $attributes = $this->value($data, 'attributes', []);
        $groupedAttributes = $this->value($data, 'groupedAttributes', []);
        $feedbackVariantAttributes = $this->value($data, 'feedbackVariantAttributes', []);

        return !empty($this->toArray($attributes))
            || !empty($this->toArray($groupedAttributes))
            || !empty($this->toArray($feedbackVariantAttributes));
    }

    /**
     * Resolve the variant dimensions that can be stated truthfully from the
     * current item document or from an explicit global configuration.
     *
     * @param array $data
     * @param array $schemaOptions
     * @return array
     */
    private function resolveVariesBy(array $data, array $schemaOptions)
    {
        $names = [];
        $configured = $this->option($schemaOptions, 'schemaVariesBy', '');

        if (is_array($configured)) {
            $configuredParts = $configured;
        } else {
            $configuredParts = preg_split('/[,;]+/', (string)$configured);
        }

        foreach ($configuredParts as $configuredPart) {
            $configuredPart = trim((string)$configuredPart);
            if ($configuredPart !== '') {
                $names[] = $configuredPart;
            }
        }

        foreach (['attributes', 'groupedAttributes', 'variation.attributes', 'feedbackVariantAttributes'] as $path) {
            $entries = $this->toArray($this->value($data, $path, []));
            foreach ($entries as $entry) {
                $entry = $this->toArray($entry);
                if (empty($entry)) {
                    continue;
                }

                $attributeName = $this->firstText($entry, [
                    'attribute.names.name',
                    'attribute.name',
                    'attributeName',
                    'names.name',
                    'name'
                ]);
                if ($attributeName !== '') {
                    $names[] = $attributeName;
                }
            }
        }

        // ProductGroup parents often have no attributes themselves. In that
        // case derive variesBy from the real child variation metadata prepared
        // by the server-side data provider.
        foreach ($this->toArray($this->option($schemaOptions, 'schemaVariantDocuments', [])) as $document) {
            $document = $this->toArray($document);
            foreach ($this->toArray($this->value($document, 'feedbackVariantAttributes', [])) as $entry) {
                $entry = $this->toArray($entry);
                $attributeName = $this->firstText($entry, ['name', 'attributeName']);
                if ($attributeName !== '') {
                    $names[] = $attributeName;
                }
            }
        }

        $variesBy = [];
        foreach ($names as $name) {
            $property = $this->mapVariantProperty($name);
            if ($property !== '' && !in_array($property, $variesBy, true)) {
                $variesBy[] = $property;
            }
        }

        return $variesBy;
    }

    /**
     * Build ProductGroup.hasVariant only from concrete PlentyONE item
     * documents already supplied with the current page. When the payload does
     * not contain sibling variations, the property is intentionally omitted.
     *
     * @param array $schemaOptions
     * @param string $canonicalUrl
     * @param int $itemId
     * @return array
     */
    private function resolveHasVariants(
        array $schemaOptions,
        $canonicalUrl,
        $itemId,
        $sellerName = '',
        $parentName = '',
        $parentDescription = '',
        array $parentVariesBy = []
    ) {
        $documents = $this->toArray($this->option(
            $schemaOptions,
            'schemaVariantDocuments',
            []
        ));

        if (empty($documents) || (int)$itemId <= 0) {
            return [];
        }

        $variants = [];
        $seenVariationIds = [];
        foreach ($documents as $document) {
            $document = $this->toArray($document);
            if (empty($document)) {
                continue;
            }

            if ((int)$this->value($document, 'item.id', 0) !== (int)$itemId) {
                continue;
            }

            if ($this->isVariationGroup($document)) {
                continue;
            }

            $variationId = (int)$this->value($document, 'variation.id', 0);
            if ($variationId <= 0 || isset($seenVariationIds[$variationId])) {
                continue;
            }

            $isSalable = $this->value($document, 'filter.isSalable', null);
            if ($isSalable !== null && !$this->toBool($isSalable)) {
                continue;
            }

            $url = $this->resolveVariantUrl(
                $document,
                $canonicalUrl,
                $itemId,
                $variationId
            );

            $childOptions = $schemaOptions;
            $childOptions['schemaVariantDocuments'] = [];
            $childOptions['schemaForceProductGroup'] = false;
            $childOptions['schemaVideoObject'] = false;
            $childOptions['schemaParentGroupName'] = $parentName;
            $childOptions['schemaParentGroupDescription'] = $parentDescription;
            $childOptions['schemaParentGroupVariesBy'] = $parentVariesBy;
            $childOptions['schemaPreferVariationShippingCosts'] = true;

            $variant = $this->build(
                $document,
                $url,
                [],
                [],
                $sellerName,
                $childOptions
            );

            if (!is_array($variant) || ($variant['@type'] ?? '') !== 'Product') {
                continue;
            }

            // Google Product snippets require every nested Product to expose
            // at least one commercial/review signal: offers, review or
            // aggregateRating. ProductSchemaBuilder normally guarantees an
            // Offer for salable variants; keep this defensive gate so a
            // partial PlentyONE child document can never leak an invalid
            // hasVariant Product into the ProductGroup.
            if (!$this->hasProductSnippetSignal($variant)) {
                continue;
            }

            // A Product nested below ProductGroup.hasVariant must actually
            // expose every property declared by the parent in variesBy. This
            // filters purchasable default/main variations that have no variant
            // attributes of their own (for example neither size nor color),
            // while keeping all concrete variants untouched.
            if (!$this->variantMatchesVariesBy($variant, $parentVariesBy)) {
                continue;
            }

            unset($variant['@context']);

            // This Product is already nested below ProductGroup.hasVariant.
            // Google documents hasVariant and isVariantOf as alternative ways
            // to express the parent relationship. Keeping a full isVariantOf
            // object here would repeat the complete parent description for
            // every child and can make large variant groups several megabytes
            // in size.
            unset($variant['isVariantOf']);

            // Ceres commonly supplies the same long item description to every
            // variation. Keep a truthful, variant-specific description without
            // duplicating the complete parent copy on every child.
            if ($parentDescription !== ''
                && isset($variant['description'])
                && $variant['description'] === $parentDescription
                && isset($variant['name'])
                && trim((string)$variant['name']) !== '') {
                $variant['description'] = (string)$variant['name'];
            }

            // One variant image is sufficient for Product.image. The parent
            // ProductGroup still carries the complete item image set, so do not
            // repeat the same gallery on every child variant.
            if (isset($variant['image']) && is_array($variant['image']) && !empty($variant['image'])) {
                $variant['image'] = $variant['image'][0];
            }

            $seenVariationIds[$variationId] = true;
            $variants[] = $variant;
        }

        return $variants;
    }

    /**
     * Check that a nested Product exposes every concrete Schema.org property
     * declared by ProductGroup.variesBy. Unknown/unsupported properties are
     * ignored here because resolveVariesBy() only emits mapped properties.
     *
     * @param array $variant
     * @param array $parentVariesBy
     * @return bool
     */
    private function variantMatchesVariesBy(array $variant, array $parentVariesBy)
    {
        foreach ($parentVariesBy as $propertyUrl) {
            $propertyUrl = trim((string)$propertyUrl);
            if ($propertyUrl === '') {
                continue;
            }

            $property = substr($propertyUrl, strrpos($propertyUrl, '/') + 1);
            if ($property === '') {
                continue;
            }

            if (!isset($variant[$property]) || trim((string)$variant[$property]) === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Convert localized PlentyONE variation attributes to the Schema.org
     * properties Google understands for product variants.
     *
     * @param array $data
     * @return array
     */
    private function resolveVariantProperties(array $data)
    {
        $values = [];
        foreach ($this->toArray($this->value($data, 'feedbackVariantAttributes', [])) as $entry) {
            $entry = $this->toArray($entry);
            $name = $this->firstText($entry, ['name', 'attributeName']);
            $value = $this->firstText($entry, ['value', 'attributeValueName']);
            if ($name === '' || $value === '') {
                continue;
            }

            $propertyUrl = $this->mapVariantProperty($name);
            if ($propertyUrl === '') {
                continue;
            }

            $property = substr($propertyUrl, strrpos($propertyUrl, '/') + 1);
            if (!isset($values[$property])) {
                $values[$property] = [];
            }
            if (!in_array($value, $values[$property], true)) {
                $values[$property][] = $value;
            }
        }

        $result = [];
        foreach ($values as $property => $propertyValues) {
            if (empty($propertyValues)) {
                continue;
            }

            if ($property === 'size' && count($propertyValues) > 1) {
                $result[$property] = implode(' × ', $propertyValues);
            } else {
                $result[$property] = implode(' / ', $propertyValues);
            }
        }

        return $result;
    }

    /**
     * Build a concise variant suffix for Product.name. Google requires a name
     * on each Product; including the real varying values also makes sibling
     * variants unambiguous without inventing marketing text.
     *
     * @param array $variantProperties
     * @return string
     */
    private function variantLabel(array $variantProperties)
    {
        $parts = [];
        foreach (['size', 'color', 'material', 'pattern'] as $property) {
            if (isset($variantProperties[$property]) && trim((string)$variantProperties[$property]) !== '') {
                $parts[] = trim((string)$variantProperties[$property]);
            }
        }

        return implode(' – ', $parts);
    }

    /**
     * @param string $name
     * @return string
     */
    private function mapVariantProperty($name)
    {
        $name = str_replace(
            ['Ä', 'Ö', 'Ü', 'ä', 'ö', 'ü', 'ß'],
            ['Ae', 'Oe', 'Ue', 'ae', 'oe', 'ue', 'ss'],
            $this->cleanText($name)
        );
        $name = strtolower($name);

        if (strpos($name, 'http://schema.org/') === 0
            || strpos($name, 'https://schema.org/') === 0) {
            return preg_replace('/^http:\/\//', 'https://', $name);
        }

        if (in_array($name, ['color', 'colour', 'farbe', 'tuchfarbe'], true)
            || strpos($name, 'farbe') !== false) {
            return 'https://schema.org/color';
        }

        if (in_array($name, ['size', 'groesse', 'breite', 'ausfall', 'mass'], true)
            || strpos($name, 'groess') !== false
            || strpos($name, 'breite') !== false
            || strpos($name, 'ausfall') !== false) {
            return 'https://schema.org/size';
        }

        if (in_array($name, ['material', 'stoff', 'gewebe'], true)
            || strpos($name, 'material') !== false) {
            return 'https://schema.org/material';
        }

        if (in_array($name, ['pattern', 'muster', 'dessin'], true)
            || strpos($name, 'muster') !== false
            || strpos($name, 'dessin') !== false) {
            return 'https://schema.org/pattern';
        }

        return '';
    }

    /**
     * @param array $data
     * @return array{price: float|null, currency: string}
     */
    private function resolvePrice(array $data)
    {
        $candidates = [
            [
                'price' => 'prices.specialOffer.unitPrice.value',
                'currency' => 'prices.specialOffer.currency'
            ],
            [
                'price' => 'prices.default.unitPrice.value',
                'currency' => 'prices.default.currency'
            ],
            [
                'price' => 'prices.default.price.value',
                'currency' => 'prices.default.currency'
            ],
            [
                'price' => 'calculatedPrices.default.unitPrice',
                'currency' => 'calculatedPrices.default.currency'
            ],
            [
                'price' => 'calculatedPrices.default.price',
                'currency' => 'calculatedPrices.default.currency'
            ]
        ];

        foreach ($candidates as $candidate) {
            $value = $this->numericValue($this->value($data, $candidate['price'], null));
            if ($value !== null && $value > 0) {
                $currency = $this->value($data, $candidate['currency'], '');
                if ($currency === '') {
                    $currency = $this->value($data, 'prices.default.currency', '');
                }

                return [
                    'price' => $value,
                    'currency' => (string)$currency
                ];
            }
        }

        return [
            'price' => null,
            'currency' => ''
        ];
    }

    /**
     * @param array $data
     * @return string|null
     */
    private function resolveAvailability(array $data)
    {
        $isSalable = $this->value($data, 'filter.isSalable', null);

        if ($isSalable !== null) {
            return $this->toBool($isSalable)
                ? 'https://schema.org/InStock'
                : 'https://schema.org/OutOfStock';
        }

        return null;
    }

    /**
     * Map the PlentyONE item condition to Schema.org without guessing when the
     * condition is unknown.
     *
     * @param array $data
     * @return string|null
     */
    private function resolveItemCondition(array $data)
    {
        $condition = $this->firstText($data, [
            'item.condition.names.name',
            'item.condition.name',
            'condition.names.name',
            'condition.name'
        ]);

        if ($condition === '') {
            return null;
        }

        $normalized = strtolower($condition);
        $normalized = str_replace(['ä', 'ö', 'ü', 'ß'], ['ae', 'oe', 'ue', 'ss'], $normalized);

        if (strpos($normalized, 'neu') !== false || strpos($normalized, 'new') !== false) {
            return 'https://schema.org/NewCondition';
        }

        if (strpos($normalized, 'general') !== false
            || strpos($normalized, 'refurb') !== false
            || strpos($normalized, 'b-ware') !== false
            || strpos($normalized, 'b ware') !== false) {
            return 'https://schema.org/RefurbishedCondition';
        }

        if (strpos($normalized, 'gebraucht') !== false || strpos($normalized, 'used') !== false) {
            return 'https://schema.org/UsedCondition';
        }

        if (strpos($normalized, 'beschaedigt') !== false || strpos($normalized, 'damaged') !== false) {
            return 'https://schema.org/DamagedCondition';
        }

        return null;
    }

    /**
     * Resolve a human-readable Product.category from category data and use the
     * canonical category path only as a final deterministic fallback.
     *
     * @param array $data
     * @param string $canonicalUrl
     * @return string
     */
    private function resolveCategory(array $data, $canonicalUrl)
    {
        $direct = $this->firstText($data, [
            'defaultCategory.details.0.name',
            'defaultCategory.details.name',
            'defaultCategory.name',
            'category.details.0.name',
            'category.details.name',
            'category.name',
            'variation.defaultCategory.details.0.name',
            'variation.defaultCategory.name',
            'item.defaultCategory.details.0.name',
            'item.defaultCategory.name'
        ]);
        if ($direct !== '') {
            return $direct;
        }

        // The canonical product URL normally contains the active storefront
        // category and is safer than joining several unrelated category links.
        $path = parse_url((string)$canonicalUrl, PHP_URL_PATH);
        if (is_string($path) && $path !== '') {
            $segments = array_values(array_filter(explode('/', trim($path, '/')), 'strlen'));
            if (count($segments) >= 2) {
                array_pop($segments);
                $fallback = [];
                foreach ($segments as $segment) {
                    $segment = rawurldecode($segment);
                    $segment = preg_replace('/[-_]+/', ' ', $segment);
                    $segment = trim((string)$segment);
                    if ($segment !== '') {
                        $fallback[] = ucwords($segment);
                    }
                }

                if (!empty($fallback)) {
                    return implode(' > ', $fallback);
                }
            }
        }

        $roots = [
            $this->value($data, 'categories', []),
            $this->value($data, 'defaultCategories', []),
            $this->value($data, 'variation.categories', []),
            $this->value($data, 'item.categories', [])
        ];

        $names = [];
        foreach ($roots as $root) {
            foreach ($this->collectCategoryNames($root) as $categoryName) {
                if (!in_array($categoryName, $names, true)) {
                    $names[] = $categoryName;
                }
            }
        }

        return empty($names) ? '' : implode(' > ', $names);
    }

    /**
     * @param mixed $value
     * @return array
     */
    private function collectCategoryNames($value)
    {
        $value = $this->toArray($value);
        if (empty($value)) {
            return [];
        }

        $names = [];

        foreach (['name', 'name1', 'nameInternal'] as $key) {
            if (array_key_exists($key, $value)) {
                $name = $this->cleanText($value[$key]);
                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }

        foreach ($value as $child) {
            if (is_array($child) || is_object($child)) {
                foreach ($this->collectCategoryNames($child) as $name) {
                    if (!in_array($name, $names, true)) {
                        $names[] = $name;
                    }
                }
            }
        }

        return $names;
    }

    /**
     * @param string $sellerName
     * @param string $canonicalUrl
     * @param array $schemaOptions
     * @return array|null
     */
    private function buildSellerOrganization($sellerName, $canonicalUrl, array $schemaOptions)
    {
        $sellerName = $this->cleanText($sellerName);
        if ($sellerName === '') {
            return null;
        }

        $origin = $this->originUrl($canonicalUrl);
        $seller = [
            '@type' => 'Organization',
            'name' => $sellerName
        ];

        if ($origin !== '') {
            $seller['@id'] = rtrim($origin, '/') . '/#organization';
            $seller['url'] = rtrim($origin, '/') . '/';
        }

        if ($this->optionBool($schemaOptions, 'schemaReturnPolicy', true)) {
            $returnPolicy = $this->resolveReturnPolicy($schemaOptions, $origin);
            if ($returnPolicy !== null) {
                $seller['hasMerchantReturnPolicy'] = $returnPolicy;
            }
        }

        return $seller;
    }

    /**
     * @param array $schemaOptions
     * @param string $origin
     * @return array|null
     */
    private function resolveReturnPolicy(array $schemaOptions, $origin)
    {
        $countries = $this->parseCountryCodes(
            $this->option($schemaOptions, 'schemaReturnCountries', 'DE')
        );
        $days = max(1, (int)$this->option($schemaOptions, 'schemaReturnDays', 14));
        $link = trim((string)$this->option(
            $schemaOptions,
            'schemaReturnPolicyUrl',
            $origin !== '' ? rtrim($origin, '/') . '/widerrufsrecht/' : ''
        ));
        $link = $this->absoluteUrl($link, $origin);

        if (empty($countries) && $link === '') {
            return null;
        }

        $policy = [
            '@type' => 'MerchantReturnPolicy',
            'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
            'merchantReturnDays' => $days,
            'returnMethod' => 'https://schema.org/ReturnByMail',
            'returnFees' => 'https://schema.org/ReturnFeesCustomerResponsibility',
            'refundType' => 'https://schema.org/FullRefund'
        ];

        if ($origin !== '') {
            $policy['@id'] = rtrim($origin, '/') . '/#merchant-return-policy';
        }

        if (!empty($countries)) {
            $policy['applicableCountry'] = count($countries) === 1 ? $countries[0] : $countries;
            $policy['returnPolicyCountry'] = $countries[0];
        }

        if ($link !== '') {
            $policy['merchantReturnLink'] = $link;
        }

        return $policy;
    }

    /**
     * Add product-specific OfferShippingDetails. PlentyONE's calculated
     * default shipping costs always win. An optional merchant-controlled
     * package/freight fallback can fill the gap when the page document omits
     * calculated costs; it never activates unless explicitly enabled.
     *
     * @param array $data
     * @param string $currency
     * @param array $schemaOptions
     * @return array|null
     */
    private function resolveShippingDetails(array $data, $currency, array $schemaOptions)
    {
        if (!$this->optionBool($schemaOptions, 'schemaShippingPolicy', true)) {
            return null;
        }

        $shippingCost = null;
        $fallbackEnabled = $this->optionBool(
            $schemaOptions,
            'schemaShippingFallbackEnabled',
            false
        );

        $preferVariationShipping = $this->optionBool(
            $schemaOptions,
            'schemaPreferVariationShippingCosts',
            false
        );

        // For concrete child variants of a ProductGroup, PlentyONE's
        // variation.defaultShippingCosts is the variant-specific calculated
        // value and must win over an item-level shipping-profile fallback.
        // Standalone products keep the merchant-controlled profile price first;
        // this preserves corrections for items whose item document exposes a
        // generic parcel default (for example 6.90) despite a different fixed
        // shipping-profile price.
        if ($preferVariationShipping) {
            $shippingCost = $this->resolvePlentyShippingCost($data);
            if (($shippingCost === null || $shippingCost < 0) && $fallbackEnabled) {
                $shippingCost = $this->resolveConfiguredShippingProfilePrice($data, $schemaOptions);
            }
        } else {
            if ($fallbackEnabled) {
                $shippingCost = $this->resolveConfiguredShippingProfilePrice($data, $schemaOptions);
            }
            if ($shippingCost === null || $shippingCost < 0) {
                $shippingCost = $this->resolvePlentyShippingCost($data);
            }
        }

        if (($shippingCost === null || $shippingCost < 0) && $fallbackEnabled) {
            $shippingCost = $this->resolveConfiguredShippingFallback($data, $schemaOptions);
        }

        if ($shippingCost === null || $shippingCost < 0) {
            return null;
        }

        $countries = $this->parseCountryCodes(
            $this->option($schemaOptions, 'schemaShippingCountries', 'DE')
        );
        if (empty($countries)) {
            return null;
        }

        $destinations = [];
        foreach ($countries as $country) {
            $destinations[] = [
                '@type' => 'DefinedRegion',
                'addressCountry' => $country
            ];
        }

        $handlingMin = max(0, (int)$this->option($schemaOptions, 'schemaHandlingTimeMin', 0));
        $handlingMax = max($handlingMin, (int)$this->option($schemaOptions, 'schemaHandlingTimeMax', 1));
        $transitMin = max(0, (int)$this->option($schemaOptions, 'schemaTransitTimeMin', 1));
        $transitMax = max($transitMin, (int)$this->option($schemaOptions, 'schemaTransitTimeMax', 3));

        return [
            '@type' => 'OfferShippingDetails',
            'shippingDestination' => count($destinations) === 1 ? $destinations[0] : $destinations,
            'shippingRate' => [
                '@type' => 'MonetaryAmount',
                'value' => round($shippingCost, 2),
                'currency' => strtoupper((string)$currency)
            ],
            'deliveryTime' => [
                '@type' => 'ShippingDeliveryTime',
                'handlingTime' => [
                    '@type' => 'QuantitativeValue',
                    'minValue' => $handlingMin,
                    'maxValue' => $handlingMax,
                    'unitCode' => 'DAY'
                ],
                'transitTime' => [
                    '@type' => 'QuantitativeValue',
                    'minValue' => $transitMin,
                    'maxValue' => $transitMax,
                    'unitCode' => 'DAY'
                ]
            ]
        ];
    }

    /**
     * Resolve PlentyONE's calculated shipping amount from the current concrete
     * variation/item document.
     *
     * @param array $data
     * @return float|null
     */
    private function resolvePlentyShippingCost(array $data)
    {
        foreach ([
            'variation.defaultShippingCosts',
            'variation.defaultShippingCost',
            'shipping.defaultShippingCosts',
            'shipping.costs'
        ] as $path) {
            $shippingCost = $this->numericValue($this->value($data, $path, null));
            if ($shippingCost !== null && $shippingCost >= 0) {
                return $shippingCost;
            }
        }

        return null;
    }

    /**
     * Resolve a configured package or freight amount. A configured shipping
     * profile match takes precedence over the gross-weight threshold.
     *
     * @param array $data
     * @param array $schemaOptions
     * @return float|null
     */
    private function resolveConfiguredShippingFallback(array $data, array $schemaOptions)
    {
        $profilePrice = $this->resolveConfiguredShippingProfilePrice($data, $schemaOptions);
        if ($profilePrice !== null) {
            return $profilePrice;
        }

        $freight = $this->matchesConfiguredFreightProfile($data, $schemaOptions);
        if (!$freight) {
            $thresholdKg = $this->numericValue($this->option(
                $schemaOptions,
                'schemaShippingFreightWeightThresholdKg',
                31.5
            ));
            $weightKg = $this->resolveGrossWeightKg($data);
            $freight = $thresholdKg !== null
                && $thresholdKg > 0
                && $weightKg !== null
                && $weightKg >= $thresholdKg;
        }

        $priceKey = $freight
            ? 'schemaShippingFreightPrice'
            : 'schemaShippingPackagePrice';
        $price = $this->numericValue($this->option($schemaOptions, $priceKey, ''));

        return $price !== null && $price >= 0 ? $price : null;
    }

    /**
     * Resolve an exact fallback price for the variation's assigned shipping
     * profile. Format: "6=6,90; 9=59,00". Semicolons or line breaks separate
     * mappings so decimal commas remain unambiguous. If several profiles are
     * assigned, the first matching profile in the configured mapping wins.
     *
     * @param array $data
     * @param array $schemaOptions
     * @return float|null
     */
    private function resolveConfiguredShippingProfilePrice(array $data, array $schemaOptions)
    {
        $configured = $this->parseShippingProfilePriceMap($this->option(
            $schemaOptions,
            'schemaShippingProfilePrices',
            ''
        ));
        if (empty($configured)) {
            return null;
        }

        $assigned = $this->resolveAssignedShippingProfileIds($data);
        if (empty($assigned)) {
            return null;
        }

        foreach ($configured as $profileId => $price) {
            if (in_array((int)$profileId, $assigned, true)) {
                // Shipping profile 54 is used for the awning shipping tiers.
                // Keep the existing profile resolution path and only replace
                // its configured fallback price for the three weight markers
                // that are actually used by these variations. This avoids an
                // additional recursive shipping-profile scan during rendering.
                if ((int)$profileId === 54) {
                    $weightG = $this->numericValue($this->value($data, 'variation.weightG', null));
                    if ($weightG !== null) {
                        $weightG = (int)$weightG;
                        if ($weightG === 1000) {
                            return 29.90;
                        }
                        if ($weightG === 10000) {
                            return 49.90;
                        }
                        if ($weightG === 100000) {
                            return 99.00;
                        }
                    }
                }

                return $price;
            }
        }

        return null;
    }

    /**
     * @param array $data
     * @param array $schemaOptions
     * @return bool
     */
    private function matchesConfiguredFreightProfile(array $data, array $schemaOptions)
    {
        $configured = $this->parsePositiveIntegerList($this->option(
            $schemaOptions,
            'schemaShippingFreightProfileIds',
            ''
        ));
        if (empty($configured)) {
            return false;
        }

        $assigned = $this->resolveAssignedShippingProfileIds($data);

        return !empty(array_intersect($configured, $assigned));
    }

    /**
     * Collect shipping profile IDs from the common plentyShop item-document
     * shapes. The recursive collector keeps compatibility with profile arrays
     * and nested objects used by different Ceres/IO payloads.
     *
     * @param array $data
     * @return array
     */
    private function resolveAssignedShippingProfileIds(array $data)
    {
        $assigned = [];
        foreach ([
            'variation.shippingProfileId',
            'variation.shippingProfileIds',
            'variation.shippingProfiles',
            'variation.itemShippingProfiles',
            'shippingProfileId',
            'shippingProfileIds',
            'shippingProfiles',
            'itemShippingProfiles',
            'item.shippingProfiles',
            'item.itemShippingProfiles'
        ] as $path) {
            $this->collectShippingProfileIds(
                $this->value($data, $path, null),
                0,
                $assigned
            );
        }

        return $assigned;
    }

    /**
     * Collect shipping profile IDs without treating unrelated numeric fields
     * inside a profile relation as profile IDs. PlentyONE relations normally
     * expose profileId; id/shippingProfileId are supported as compatible
     * alternative shapes.
     *
     * @param mixed $value
     * @param int $depth
     * @param array $ids
     * @return void
     */
    private function collectShippingProfileIds($value, $depth, array &$ids)
    {
        if ($depth > 5 || $value === null) {
            return;
        }

        if (!is_array($value) && !is_object($value)) {
            if (is_numeric($value) && (int)$value > 0) {
                $id = (int)$value;
                if (!in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }
            return;
        }

        $array = $this->toArray($value);
        foreach (['profileId', 'shippingProfileId'] as $key) {
            if (isset($array[$key]) && is_numeric($array[$key]) && (int)$array[$key] > 0) {
                $id = (int)$array[$key];
                if (!in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
                return;
            }
        }

        // Some payloads expose a bare profile model where `id` itself is the
        // shipping profile ID. Use it only for associative profile objects,
        // not for arbitrary nested relation metadata.
        if (isset($array['id']) && is_numeric($array['id']) && (int)$array['id'] > 0
            && (isset($array['name']) || isset($array['backendName']) || isset($array['isParcelServicePreset']))) {
            $id = (int)$array['id'];
            if (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
            return;
        }

        foreach ($array as $child) {
            $this->collectShippingProfileIds($child, $depth + 1, $ids);
        }
    }

    /**
     * @param mixed $value
     * @return array
     */
    private function parseShippingProfilePriceMap($value)
    {
        if (is_array($value)) {
            $entries = $value;
        } else {
            $entries = preg_split('/[;\r\n]+/', trim((string)$value));
        }

        $map = [];
        foreach ($entries as $entry) {
            if (is_array($entry) || is_object($entry)) {
                $entry = $this->toArray($entry);
                $profileId = isset($entry['profileId']) ? (int)$entry['profileId'] : 0;
                $price = isset($entry['price']) ? $this->numericValue($entry['price']) : null;
            } else {
                $parts = preg_split('/\s*[=:]\s*/', trim((string)$entry), 2);
                if (count($parts) !== 2 || !is_numeric($parts[0])) {
                    continue;
                }
                $profileId = (int)$parts[0];
                $price = $this->numericValue($parts[1]);
            }

            if ($profileId <= 0 || $price === null || $price < 0) {
                continue;
            }

            $map[$profileId] = $price;
        }

        return $map;
    }

    /**
     * PlentyONE exposes gross variation weight in grams.
     *
     * @param array $data
     * @return float|null
     */
    private function resolveGrossWeightKg(array $data)
    {
        foreach (['variation.weightG', 'variation.weightNetG'] as $path) {
            $grams = $this->numericValue($this->value($data, $path, null));
            if ($grams !== null && $grams >= 0) {
                return $grams / 1000;
            }
        }

        return null;
    }

    /**
     * @param mixed $value
     * @return array
     */
    private function parsePositiveIntegerList($value)
    {
        if (is_array($value)) {
            $parts = $value;
        } else {
            $parts = preg_split('/[,;\s]+/', trim((string)$value));
        }

        $ids = [];
        foreach ($parts as $part) {
            if (!is_numeric($part) || (int)$part <= 0) {
                continue;
            }

            $id = (int)$part;
            if (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param mixed $value
     * @param int $depth
     * @param array $ids
     * @return void
     */
    private function collectPositiveIntegers($value, $depth, array &$ids)
    {
        if ($depth > 5 || $value === null) {
            return;
        }

        if (!is_array($value) && !is_object($value)) {
            if (is_numeric($value) && (int)$value > 0) {
                $id = (int)$value;
                if (!in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }
            return;
        }

        foreach ($this->toArray($value) as $child) {
            $this->collectPositiveIntegers($child, $depth + 1, $ids);
        }
    }

    /**
     * VideoObject is optional and only emitted when Google's required fields
     * are present. This prevents incomplete video markup on products without a
     * configured video.
     *
     * @param array $schemaOptions
     * @param string $canonicalUrl
     * @param string $productName
     * @param string $productDescription
     * @return array|null
     */
    private function resolveVideoObject(
        array $schemaOptions,
        $canonicalUrl,
        $productName,
        $productDescription
    ) {
        if (!$this->optionBool($schemaOptions, 'schemaVideoObject', false)) {
            return null;
        }

        $embedUrl = $this->absoluteUrl(
            $this->option($schemaOptions, 'schemaVideoEmbedUrl', ''),
            $canonicalUrl
        );
        $thumbnailUrl = $this->absoluteUrl(
            $this->option($schemaOptions, 'schemaVideoThumbnailUrl', ''),
            $canonicalUrl
        );
        if ($thumbnailUrl === '') {
            $thumbnailUrl = $this->youtubeThumbnail($embedUrl);
        }

        $uploadDate = trim((string)$this->option($schemaOptions, 'schemaVideoUploadDate', ''));
        if ($uploadDate !== '' && strtotime($uploadDate) === false) {
            $uploadDate = '';
        }

        if ($embedUrl === '' || $thumbnailUrl === '' || $uploadDate === '') {
            return null;
        }

        $videoName = $this->cleanText($this->option($schemaOptions, 'schemaVideoName', ''));
        if ($videoName === '') {
            $videoName = $productName . ' – Produktvideo';
        }

        $video = [
            '@type' => 'VideoObject',
            'name' => $videoName,
            'thumbnailUrl' => $thumbnailUrl,
            'uploadDate' => $uploadDate,
            'embedUrl' => $embedUrl
        ];

        if ($canonicalUrl !== '') {
            $video['@id'] = rtrim($canonicalUrl, '/') . '#video';
        }

        $description = $this->cleanText($this->option($schemaOptions, 'schemaVideoDescription', ''));
        if ($description === '') {
            $description = $productDescription;
        }
        if ($description !== '') {
            $video['description'] = $description;
        }

        $duration = strtoupper(trim((string)$this->option($schemaOptions, 'schemaVideoDuration', '')));
        if ($duration !== '' && preg_match('/^P(?:\d+D)?(?:T(?:\d+H)?(?:\d+M)?(?:\d+(?:\.\d+)?S)?)?$/', $duration) === 1) {
            $video['duration'] = $duration;
        }

        return $video;
    }

    /**
     * @param string $url
     * @return string
     */
    private function youtubeThumbnail($url)
    {
        $url = trim((string)$url);
        if ($url === '') {
            return '';
        }

        $patterns = [
            '/youtube(?:-nocookie)?\.com\/embed\/([A-Za-z0-9_-]{6,})/i',
            '/youtube\.com\/watch\?[^#]*v=([A-Za-z0-9_-]{6,})/i',
            '/youtu\.be\/([A-Za-z0-9_-]{6,})/i'
        ];

        foreach ($patterns as $pattern) {
            $matches = [];
            if (preg_match($pattern, $url, $matches) === 1 && !empty($matches[1])) {
                return 'https://i.ytimg.com/vi/' . $matches[1] . '/hqdefault.jpg';
            }
        }

        return '';
    }

    /**
     * @param array $data
     * @param string $canonicalUrl
     * @return array
     */
    private function resolveImages(array $data, $canonicalUrl)
    {
        $images = [];
        $imageLists = [
            $this->value($data, 'images.variation', []),
            $this->value($data, 'images.all', [])
        ];

        foreach ($imageLists as $imageList) {
            if (is_object($imageList)) {
                $imageList = $this->toArray($imageList);
            }

            if (!is_array($imageList)) {
                continue;
            }

            foreach ($imageList as $image) {
                if (count($images) >= 10) {
                    break 2;
                }

                if (is_string($image)) {
                    $url = trim($image);
                } else {
                    $image = $this->toArray($image);
                    $url = $this->firstRaw($image, ['url', 'urlMiddle', 'urlPreview']);
                }

                $url = $this->absoluteUrl($url, $canonicalUrl);
                if ($url !== '' && !in_array($url, $images, true)) {
                    $images[] = $url;
                }
            }
        }

        return $images;
    }

    /**
     * @param array $data
     * @return array|null
     */
    private function resolveBarcode(array $data)
    {
        $barcodes = $this->value($data, 'barcodes', []);
        if (is_object($barcodes)) {
            $barcodes = $this->toArray($barcodes);
        }

        if (!is_array($barcodes)) {
            return null;
        }

        foreach ($barcodes as $barcode) {
            $barcode = $this->toArray($barcode);
            $code = $this->firstRaw($barcode, ['code', 'barcode', 'value']);
            $digits = preg_replace('/\D+/', '', $code);

            $propertyByLength = [
                8 => 'gtin8',
                12 => 'gtin12',
                13 => 'gtin13',
                14 => 'gtin14'
            ];

            $length = strlen($digits);
            if (isset($propertyByLength[$length])) {
                return [
                    'property' => $propertyByLength[$length],
                    'value' => $digits
                ];
            }
        }

        return null;
    }

    /**
     * Resolve a stable Schema.org Product/ProductGroup name from the PlentyONE
     * item document. Ceres/IO payloads are not completely uniform across item
     * contexts, so use all known textual locations before falling back to a
     * concrete variation identifier. This guarantees that an otherwise valid
     * Product or ProductGroup is never emitted without Schema.org `name`.
     *
     * @param array $data
     * @param array $schemaOptions
     * @return string
     */
    private function resolveProductName(array $data, array $schemaOptions = [])
    {
        $name = $this->firstText($data, [
            'texts.name1',
            'texts.name2',
            'texts.name3',
            'texts.name',
            'item.texts.name1',
            'item.texts.name2',
            'item.texts.name3',
            'item.texts.name',
            'variation.name',
            'variation.itemName',
            'variation.model',
            'item.name'
        ]);

        if ($name !== '') {
            return $name;
        }

        // Nested variants can safely inherit the already resolved parent name.
        // Add a concrete variation number where possible so sibling products
        // stay unambiguous even if an IO child document omits its text block.
        $parentName = $this->cleanText($this->option(
            $schemaOptions,
            'schemaParentGroupName',
            ''
        ));
        $variationNumber = $this->firstRaw($data, [
            'variation.number',
            'variation.externalId'
        ]);

        if ($parentName !== '') {
            return $variationNumber !== ''
                ? $parentName . ' – ' . $variationNumber
                : $parentName;
        }

        // A PlentyONE variation number is a factual product identifier and is
        // preferable to emitting invalid Product markup without any name.
        if ($variationNumber !== '') {
            return $variationNumber;
        }

        return '';
    }

    /**
     * @param mixed $data
     * @param array $paths
     * @return string
     */
    private function firstText($data, array $paths)
    {
        foreach ($paths as $path) {
            $text = $this->cleanText($this->value($data, $path, ''));
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    /**
     * @param mixed $data
     * @param array $paths
     * @return string
     */
    private function firstRaw($data, array $paths)
    {
        foreach ($paths as $path) {
            $value = $this->value($data, $path, '');
            if (!is_array($value) && !is_object($value) && $value !== null) {
                $value = trim((string)$value);
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return '';
    }

    /**
     * @param mixed $data
     * @param string $path
     * @param mixed $default
     * @return mixed
     */
    private function value($data, $path, $default = null)
    {
        $segments = explode('.', $path);
        $current = $data;

        foreach ($segments as $segment) {
            if (is_array($current) && array_key_exists($segment, $current)) {
                $current = $current[$segment];
                continue;
            }

            return $default;
        }

        return $current;
    }

    /**
     * @param mixed $value
     * @return array
     */
    private function toArray($value)
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_object($value)) {
            $encoded = json_encode($value);
            if ($encoded !== false) {
                $decoded = json_decode($encoded, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        return [];
    }

    /**
     * @param mixed $value
     * @return string
     */
    private function cleanText($value)
    {
        if (is_array($value) || is_object($value) || $value === null) {
            return '';
        }

        $text = html_entity_decode(strip_tags((string)$value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text);
        return trim((string)$text);
    }

    /**
     * @param mixed $value
     * @return float|null
     */
    private function numericValue($value)
    {
        if (is_int($value) || is_float($value)) {
            return (float)$value;
        }

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $value = preg_replace('/[^0-9,.-]+/', '', $value);
        if (substr_count($value, ',') === 1 && substr_count($value, '.') === 0) {
            $value = str_replace(',', '.', $value);
        } else {
            $value = str_replace(',', '', $value);
        }

        return is_numeric($value) ? (float)$value : null;
    }

    /**
     * @param mixed $value
     * @return bool
     */
    private function toBool($value)
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int)$value !== 0;
        }

        return in_array(strtolower(trim((string)$value)), ['true', 'yes', 'on'], true);
    }

    /**
     * @param array $options
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    private function option(array $options, $key, $default = null)
    {
        return array_key_exists($key, $options) && $options[$key] !== null
            ? $options[$key]
            : $default;
    }

    /**
     * @param array $options
     * @param string $key
     * @param bool $default
     * @return bool
     */
    private function optionBool(array $options, $key, $default)
    {
        return $this->toBool($this->option($options, $key, $default));
    }

    /**
     * @param mixed $value
     * @return array
     */
    private function parseCountryCodes($value)
    {
        if (is_array($value)) {
            $parts = $value;
        } else {
            $parts = preg_split('/[,;\s]+/', strtoupper(trim((string)$value)));
        }

        $countries = [];
        foreach ($parts as $part) {
            $country = strtoupper(trim((string)$part));
            if (preg_match('/^[A-Z]{2}$/', $country) === 1 && !in_array($country, $countries, true)) {
                $countries[] = $country;
            }
        }

        return $countries;
    }

    /**
     * @param string $url
     * @return string
     */
    private function originUrl($url)
    {
        $scheme = parse_url((string)$url, PHP_URL_SCHEME);
        $host = parse_url((string)$url, PHP_URL_HOST);

        if (!is_string($host) || $host === '') {
            return '';
        }

        return (is_string($scheme) && $scheme !== '' ? $scheme : 'https') . '://' . $host;
    }

    /**
     * Resolve the public URL for a nested PlentyONE variation.
     *
     * PlentyONE's SingleItem result may expose only texts.urlPath for sibling
     * variations. On shops that use the standard Ceres/Plenty route suffix
     * `_ITEMID_VARIATIONID`, that path points to the shared slug and would be
     * a 404 or would fail to preselect the requested variation. Prefer a real
     * child canonical URL when present; otherwise derive the child suffix only
     * when the current canonical URL proves that this storefront uses the
     * standard Plenty route format. Custom URL schemes therefore remain
     * untouched.
     *
     * @param array $document
     * @param string $canonicalUrl
     * @param int $itemId
     * @param int $variationId
     * @return string
     */
    private function resolveVariantUrl(array $document, $canonicalUrl, $itemId, $variationId)
    {
        $url = $this->firstRaw($document, [
            'urls.canonical',
            'url',
            'texts.urlPath'
        ]);
        $url = $this->absoluteUrl($url, $canonicalUrl);
        if ($url === '') {
            $url = trim((string)$canonicalUrl);
        }

        if ($url === '' || (int)$itemId <= 0 || (int)$variationId <= 0) {
            return $url;
        }

        $canonicalPath = parse_url((string)$canonicalUrl, PHP_URL_PATH);
        if (!is_string($canonicalPath) || $canonicalPath === '') {
            return $url;
        }

        $itemPattern = (string)(int)$itemId;
        if (!preg_match('/_' . $itemPattern . '_\\d+\\/?$/', $canonicalPath)) {
            // Four & More, Mephisto and Billiard Royal currently use the Plenty
            // suffix. Other/custom storefront routes are deliberately left as
            // supplied by PlentyONE for backwards compatibility.
            return $url;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['path'])) {
            return $url;
        }

        $path = (string)$parts['path'];
        $targetSuffix = '_' . (int)$itemId . '_' . (int)$variationId;
        if (preg_match('/' . $targetSuffix . '\\/?$/', $path)) {
            return $url;
        }

        // Replace another variation suffix of the same item when PlentyONE
        // returned the active page URL; otherwise append the suffix to the
        // shared urlPath/slug supplied for the sibling document.
        $basePath = preg_replace(
            '/_' . $itemPattern . '_\\d+\\/?$/',
            '',
            rtrim($path, '/')
        );
        if (!is_string($basePath) || $basePath === '') {
            return $url;
        }

        $parts['path'] = rtrim($basePath, '/') . $targetSuffix;
        return $this->buildUrlFromParts($parts);
    }

    /**
     * A nested Product must have at least one of the signals required by
     * Google's Product snippet eligibility rules.
     *
     * @param array $variant
     * @return bool
     */
    private function hasProductSnippetSignal(array $variant)
    {
        if (isset($variant['offers']) && is_array($variant['offers']) && !empty($variant['offers'])) {
            return true;
        }

        if (isset($variant['review']) && !empty($variant['review'])) {
            return true;
        }

        return isset($variant['aggregateRating'])
            && is_array($variant['aggregateRating'])
            && !empty($variant['aggregateRating']);
    }

    /**
     * Rebuild a URL after changing only its path component.
     *
     * @param array $parts
     * @return string
     */
    private function buildUrlFromParts(array $parts)
    {
        $url = '';

        if (isset($parts['scheme']) && $parts['scheme'] !== '') {
            $url .= $parts['scheme'] . '://';
        } elseif (isset($parts['host']) && $parts['host'] !== '') {
            $url .= '//';
        }

        if (isset($parts['user']) && $parts['user'] !== '') {
            $url .= $parts['user'];
            if (isset($parts['pass']) && $parts['pass'] !== '') {
                $url .= ':' . $parts['pass'];
            }
            $url .= '@';
        }

        if (isset($parts['host']) && $parts['host'] !== '') {
            $url .= $parts['host'];
        }
        if (isset($parts['port']) && (int)$parts['port'] > 0) {
            $url .= ':' . (int)$parts['port'];
        }

        $url .= isset($parts['path']) ? (string)$parts['path'] : '';

        if (isset($parts['query']) && $parts['query'] !== '') {
            $url .= '?' . $parts['query'];
        }
        if (isset($parts['fragment']) && $parts['fragment'] !== '') {
            $url .= '#' . $parts['fragment'];
        }

        return $url;
    }

    /**
     * @param string $url
     * @param string $canonicalUrl
     * @return string
     */
    private function absoluteUrl($url, $canonicalUrl)
    {
        $url = trim((string)$url);
        if ($url === '') {
            return '';
        }

        if (strpos($url, '//') === 0) {
            $scheme = parse_url($canonicalUrl, PHP_URL_SCHEME);
            return ($scheme !== null && $scheme !== '' ? $scheme : 'https') . ':' . $url;
        }

        if (preg_match('/^https?:\/\//i', $url)) {
            return $url;
        }

        $scheme = parse_url($canonicalUrl, PHP_URL_SCHEME);
        $host = parse_url($canonicalUrl, PHP_URL_HOST);
        if ($host !== null && $host !== '') {
            return ($scheme !== null && $scheme !== '' ? $scheme : 'https') . '://' . $host . '/' . ltrim($url, '/');
        }

        return $url;
    }
}
