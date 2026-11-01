<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Sections;

use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Doctrine\Common\Collections\ArrayCollection;
use Domain\Entities\MenuSection;
use Domain\Services\OptionGroupWriter;
use Domain\Services\TranslationWriter;

/** Applies parsed SectionInput data to a section. Returns field errors or null. */
final class SectionWriter
{
    public function __construct(
        private TranslationWriter $translations,
        private OptionGroupWriter $groups,
        private MenuApiSupport $support
    ) {
    }

    /** Field errors for parsed data that the parser cannot know (an id that is no printer). Never mutates. */
    public function validate(array $data): array
    {
        $errors = [];
        if (array_key_exists('ownPrinterIds', $data) && $this->support->printersFor($data['ownPrinterIds']) === null) {
            $errors['ownPrinterIds'] = 'Άγνωστος εκτυπωτής';
        }
        return $errors;
    }

    public function apply(MenuSection $section, array $data): ?array
    {
        // Re-checked here although validate() ran: apply() is reachable from callers that skip it, and the list
        // is replaced wholesale, so an unchecked id would be written as the section's whole default.
        if (array_key_exists('ownPrinterIds', $data)) {
            $printers = $this->support->printersFor($data['ownPrinterIds']);
            if ($printers === null) {
                return ['ownPrinterIds' => 'Άγνωστος εκτυπωτής'];
            }
            $section->setPrinters(new ArrayCollection($printers));
        }
        if (array_key_exists('translations', $data)) {
            $this->translations->applyToSection($section, $data['translations'], $this->support->languages());
        }
        if (array_key_exists('optionGroups', $data)) {
            $this->groups->replaceOnSection($section, $data['optionGroups']);
        }
        if (array_key_exists('isActive', $data)) {
            $section->setIsActive($data['isActive']);
        }
        return null;
    }
}
