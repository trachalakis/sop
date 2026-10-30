<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Sections;

use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Domain\Entities\MenuSection;
use Domain\Services\CategoryRouting;
use Domain\Services\OptionGroupWriter;
use Domain\Services\TranslationWriter;

/** Applies parsed SectionInput data to a section. Returns field errors (unknown printers) or null. */
final class SectionWriter
{
    public function __construct(
        private TranslationWriter $translations,
        private OptionGroupWriter $groups,
        private MenuApiSupport $support,
        private CategoryRouting $routing
    ) {
    }

    /** Field errors for parsed data that the parser cannot know (unknown/inactive printers). */
    public function validate(array $data): array
    {
        $errors = [];
        if (array_key_exists('printerIds', $data) && $this->support->printersFor($data['printerIds']) === null) {
            $errors['printerIds'] = 'Άγνωστος εκτυπωτής';
        }
        return $errors;
    }

    public function apply(MenuSection $section, array $data): ?array
    {
        if (array_key_exists('printerIds', $data)) {
            $printers = $this->support->printersFor($data['printerIds']);
            if ($printers === null) {
                return ['printerIds' => 'Άγνωστος εκτυπωτής'];
            }
            // Through CategoryRouting, never $section->setPrinters(): the section table routes nothing at print
            // time, so a drawer that wrote only it changed nothing that prints (spec 1.5). One service owns this,
            // and it writes the item table too.
            //
            // The governed set is activePrinters(), which is exactly what this drawer lists and what printersFor()
            // validates against: unchecking one of them removes it, bill printers included, while a route to an
            // inactive printer - which the drawer cannot show, so the owner cannot have meant to drop it - is
            // preserved. Passing $printers here instead would make the drawer able to add a route it could never
            // remove.
            $this->routing->setForSection($section, $printers, $this->support->activePrinters());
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
