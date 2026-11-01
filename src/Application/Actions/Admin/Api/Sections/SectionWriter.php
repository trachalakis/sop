<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Sections;

use Application\Actions\Admin\Api\Menus\MenuApiSupport;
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

    /** Field errors for parsed data that the parser cannot know. None yet: a section's fields are all validated by SectionInput. */
    public function validate(array $data): array
    {
        return [];
    }

    public function apply(MenuSection $section, array $data): ?array
    {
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
