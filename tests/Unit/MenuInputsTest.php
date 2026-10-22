<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Actions\Admin\Api\Menus\Input\ItemInput;
use Application\Actions\Admin\Api\Menus\Input\OptionGroupsInput;
use Application\Actions\Admin\Api\Menus\Input\SectionInput;
use Application\Actions\Admin\Api\Menus\Input\TranslationsInput;
use Domain\Enums\PriceUnit;
use PHPUnit\Framework\TestCase;

final class MenuInputsTest extends TestCase
{
    private const CODES = ['el', 'en'];

    public function test_option_groups_normalise_and_cap_max_choices(): void
    {
        $r = OptionGroupsInput::parse([
            ['title' => ' Side ', 'isRequired' => true, 'maxChoices' => 5, 'choices' => [['name' => ' Fries ', 'price' => 0], ['name' => 'Salad', 'price' => '1.5'], ['name' => '   ', 'price' => 9]]],
        ]);
        $this->assertNull($r['error']);
        $this->assertSame([['title' => 'Side', 'isRequired' => true, 'maxChoices' => 2, 'choices' => [['name' => 'Fries', 'price' => 0.0], ['name' => 'Salad', 'price' => 1.5]]]], $r['groups']);
    }

    public function test_option_groups_reject_bad_shapes(): void
    {
        $this->assertNotNull(OptionGroupsInput::parse('nope')['error']);
        $this->assertNotNull(OptionGroupsInput::parse([['title' => 'X', 'choices' => []]])['error'], 'group without choices');
        $this->assertNotNull(OptionGroupsInput::parse([['title' => '', 'choices' => [['name' => 'a', 'price' => 0]]]])['error'], 'empty title');
        $this->assertNotNull(OptionGroupsInput::parse([['title' => 'X', 'maxChoices' => 0, 'choices' => [['name' => 'a', 'price' => 0]]]])['error'], 'maxChoices < 1');
        $this->assertNotNull(OptionGroupsInput::parse([['title' => 'X', 'maxChoices' => 11, 'choices' => [['name' => 'a', 'price' => 0]]]])['error'], 'maxChoices > 10');
        $this->assertNotNull(OptionGroupsInput::parse([['title' => 'X', 'choices' => [['name' => 'a', 'price' => -1]]]])['error'], 'negative price');
        $this->assertNotNull(OptionGroupsInput::parse([['title' => 'X', 'choices' => [['name' => 'a', 'price' => '1e400']]]])['error'], 'non-finite price');
        $this->assertSame([], OptionGroupsInput::parse([])['groups']);
    }

    public function test_translations_require_default_name_and_allow_clearing_others(): void
    {
        $r = TranslationsInput::parse(['el' => ['name' => ' Σουβλάκι ', 'description' => ' Χοιρινό '], 'en' => ['name' => '', 'description' => '']], self::CODES, 'el', true, true);
        $this->assertSame([], $r['errors']);
        $this->assertSame(['el' => ['name' => 'Σουβλάκι', 'description' => 'Χοιρινό'], 'en' => ['name' => '', 'description' => null]], $r['translations']);

        $missing = TranslationsInput::parse(['en' => ['name' => 'Souvlaki']], self::CODES, 'el', true, false);
        $this->assertArrayHasKey('name', $missing['errors']);

        $partial = TranslationsInput::parse(['en' => ['name' => 'Souvlaki']], self::CODES, 'el', false, false);
        $this->assertSame([], $partial['errors']);
        $this->assertSame(['en' => ['name' => 'Souvlaki', 'description' => null]], $partial['translations']);

        $emptyDefault = TranslationsInput::parse(['el' => ['name' => '  ']], self::CODES, 'el', false, false);
        $this->assertArrayHasKey('name', $emptyDefault['errors'], 'default language can never be emptied');

        $unknown = TranslationsInput::parse(['de' => ['name' => 'x']], self::CODES, 'el', false, false);
        $this->assertArrayHasKey('translations', $unknown['errors']);

        $long = TranslationsInput::parse(['el' => ['name' => str_repeat('α', 129)]], self::CODES, 'el', false, false);
        $this->assertArrayHasKey('name', $long['errors']);
    }

    public function test_item_input_create_requires_price_and_default_name(): void
    {
        $r = ItemInput::parse(['translations' => ['el' => ['name' => 'Μπύρα']], 'price' => '4.50', 'priceUnit' => 'item', 'printerIds' => ['3', 4]], self::CODES, 'el', true);
        $this->assertSame([], $r['errors']);
        $this->assertSame(4.5, $r['data']['price']);
        $this->assertSame(PriceUnit::item, $r['data']['priceUnit']);
        $this->assertSame([3, 4], $r['data']['printerIds']);
        $this->assertTrue($r['data']['isActive']);
        $this->assertTrue($r['data']['inStock']);
        $this->assertFalse($r['data']['isDrink']);
        $this->assertArrayNotHasKey('optionGroups', $r['data'], 'absent groups mean "use the section defaults"');

        $bad = ItemInput::parse(['translations' => ['en' => ['name' => 'Beer']], 'price' => -1, 'priceUnit' => 'ton', 'availableQuantity' => -3, 'fiscalDepartment' => 'x', 'barcode' => str_repeat('1', 65)], self::CODES, 'el', true);
        foreach (['name', 'price', 'priceUnit', 'availableQuantity', 'fiscalDepartment', 'barcode'] as $field) {
            $this->assertArrayHasKey($field, $bad['errors'], $field);
        }
        $infinite = ItemInput::parse(['translations' => ['el' => ['name' => 'Μπύρα']], 'price' => '1e400'], self::CODES, 'el', true);
        $this->assertArrayHasKey('price', $infinite['errors'], 'non-finite price');
    }

    public function test_item_input_update_is_partial(): void
    {
        $r = ItemInput::parse(['inStock' => false, 'optionGroups' => [], 'sectionId' => '12'], self::CODES, 'el', false);
        $this->assertSame([], $r['errors']);
        $this->assertSame(['inStock' => false, 'optionGroups' => [], 'sectionId' => 12], $r['data']);
    }

    public function test_section_input(): void
    {
        $r = SectionInput::parse(['translations' => ['el' => ['name' => 'Ψητά']], 'printerIds' => [1], 'optionGroups' => [['title' => 'Sauce', 'choices' => [['name' => 'BBQ', 'price' => 0]]]]], self::CODES, 'el', true);
        $this->assertSame([], $r['errors']);
        $this->assertSame(['el' => ['name' => 'Ψητά', 'description' => null]], $r['data']['translations']);
        $this->assertSame([1], $r['data']['printerIds']);
        $this->assertSame('Sauce', $r['data']['optionGroups'][0]['title']);
        $this->assertSame(1, $r['data']['optionGroups'][0]['maxChoices']);
        $this->assertFalse($r['data']['optionGroups'][0]['isRequired']);

        $bad = SectionInput::parse(['printerIds' => 'x'], self::CODES, 'el', true);
        $this->assertArrayHasKey('name', $bad['errors']);
        $this->assertArrayHasKey('printerIds', $bad['errors']);
    }

    public function test_malformed_translation_entries_and_array_values_are_rejected(): void
    {
        $r = TranslationsInput::parse(['en' => 'Souvlaki'], self::CODES, 'el', false, false);
        $this->assertArrayHasKey('translations', $r['errors']);
        $this->assertSame([], $r['translations'], 'nothing is marked for deletion');

        $r = TranslationsInput::parse(['el' => ['name' => ['x']]], self::CODES, 'el', true, true);
        $this->assertArrayHasKey('name', $r['errors']);

        $this->assertNotNull(OptionGroupsInput::parse([['title' => ['x'], 'choices' => [['name' => 'a', 'price' => 0]]]])['error']);
        $this->assertNotNull(OptionGroupsInput::parse([['title' => 'X', 'choices' => [['name' => ['a'], 'price' => 0]]]])['error']);

        $item = ItemInput::parse(['barcode' => ['1'], 'priceUnit' => ['kg']], self::CODES, 'el', false);
        $this->assertArrayHasKey('barcode', $item['errors']);
        $this->assertArrayHasKey('priceUnit', $item['errors']);
    }
}
