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
    /**
     * What a client is told when it sends `printerIds`. It names where routing is edited instead, because the
     * alternative - accepting the field and ignoring it - is the same class of lie as the control this replaced:
     * the owner would be shown a save that took and a routing change that never happened.
     */
    public const ROUTING_MOVED = 'Η δρομολόγηση εκτυπωτών αλλάζει πλέον από τη σελίδα «Εκτυπωτές»';

    public function __construct(
        private TranslationWriter $translations,
        private OptionGroupWriter $groups,
        private MenuApiSupport $support
    ) {
    }

    /**
     * Field errors for parsed data that the parser cannot know.
     *
     * A category's printers are no longer editable here (spec 1.5, ruling 14). Routing is per item, and a binary
     * checkbox cannot faithfully edit three-state data: 9 of the 144 live cells are partial, so a control that
     * prefilled "checked" from "at least one item routes here" would add 53 routes nobody asked for on the next
     * save, while prefilling from the empty section mirror - which is what the drawer did - would have destroyed
     * 684 routes across 65 sections. The three-state matrix on the Printers page is the instrument for this, and
     * CategoryRouting is what it writes through.
     */
    public function validate(array $data): array
    {
        $errors = [];
        if (array_key_exists('printerIds', $data)) {
            $errors['printerIds'] = self::ROUTING_MOVED;
        }
        return $errors;
    }

    public function apply(MenuSection $section, array $data): ?array
    {
        // Refused here too, not only in validate(): apply() is reachable from every caller that forgets to validate
        // first, and the one thing that must never happen is a silent drop.
        if (array_key_exists('printerIds', $data)) {
            return ['printerIds' => self::ROUTING_MOVED];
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
