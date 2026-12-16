<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Items;

use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Doctrine\Common\Collections\ArrayCollection;
use Domain\Entities\MenuItem;
use Domain\Services\OptionGroupWriter;
use Domain\Services\TranslationWriter;

/** Applies parsed ItemInput data (except sectionId) to an item. Returns field errors or null. */
final class ItemWriter
{
    public const VAT_UNKNOWN = 'Άγνωστος συντελεστής ΦΠΑ';

    public function __construct(private TranslationWriter $translations, private OptionGroupWriter $groups, private MenuApiSupport $support)
    {
    }

    /** Field errors for parsed data that the parser cannot know (an id that is no printer). Never mutates. */
    public function validate(array $data): array
    {
        $errors = [];
        if (array_key_exists('printerIds', $data) && $this->support->printersFor($data['printerIds']) === null) {
            $errors['printerIds'] = 'Άγνωστος εκτυπωτής';
        }
        if (($data['vatRateId'] ?? null) !== null && $this->support->vatRateFor($data['vatRateId']) === null) {
            $errors['vatRateId'] = self::VAT_UNKNOWN;
        }
        return $errors;
    }

    public function apply(MenuItem $item, array $data): ?array
    {
        if (array_key_exists('printerIds', $data)) {
            $printers = $this->support->printersFor($data['printerIds']);
            if ($printers === null) {
                return ['printerIds' => 'Άγνωστος εκτυπωτής'];
            }
            $item->setPrinters(new ArrayCollection($printers));
        }
        if (array_key_exists('vatRateId', $data)) {
            $rate = $data['vatRateId'] === null ? null : $this->support->vatRateFor($data['vatRateId']);
            if ($data['vatRateId'] !== null && $rate === null) {
                return ['vatRateId' => self::VAT_UNKNOWN];
            }
            $item->setVatRate($rate);
        }
        if (array_key_exists('translations', $data)) {
            $this->translations->applyToItem($item, $data['translations'], $this->support->languages());
        }
        if (array_key_exists('price', $data)) {
            $item->setPrice($data['price']);
        }
        if (array_key_exists('priceUnit', $data)) {
            $item->setPriceUnit($data['priceUnit']);
        }
        foreach (['isActive' => 'setIsActive', 'inStock' => 'setInStock', 'isDrink' => 'setIsDrink', 'trackAvailableQuantity' => 'setTrackAvailableQuantity', 'availableQuantity' => 'setAvailableQuantity', 'barcode' => 'setBarcode', 'fiscalDepartment' => 'setFiscalDepartment'] as $key => $setter) {
            if (array_key_exists($key, $data)) {
                $item->$setter($data[$key]);
            }
        }
        if (array_key_exists('optionGroups', $data)) {
            $this->groups->replaceOnItem($item, $data['optionGroups']);
        }
        return null;
    }
}
