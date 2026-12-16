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
    /** The active languages as the API passes them: locale by id. A language is its row; the id is the key. */
    private const LANGS = [self::EL => 'el_GR', self::EN => 'en_EN'];
    private const EL = 2;
    private const EN = 1;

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
        // A choice may take money off the item (a half portion): 15 live extras are negative, and refusing them
        // made their items unsaveable. Only a number out of all proportion is refused, either way.
        $half = OptionGroupsInput::parse([['title' => 'Έξτρα', 'choices' => [['name' => 'μισή μερίδα', 'price' => -3.5], ['name' => 'Take away', 'price' => '-0.50']]]]);
        $this->assertNull($half['error']);
        $this->assertSame([-3.5, -0.5], array_column($half['groups'][0]['choices'], 'price'));
        foreach ([-100000.01, 100000.01, 'abc', INF] as $bad) {
            $this->assertNotNull(OptionGroupsInput::parse([['title' => 'X', 'choices' => [['name' => 'a', 'price' => $bad]]]])['error'], var_export($bad, true));
        }
        $this->assertNotNull(OptionGroupsInput::parse([['title' => 'X', 'choices' => []]])['error'], 'group without choices');
        $this->assertNotNull(OptionGroupsInput::parse([['title' => '', 'choices' => [['name' => 'a', 'price' => 0]]]])['error'], 'empty title');
        $this->assertNotNull(OptionGroupsInput::parse([['title' => 'X', 'maxChoices' => 0, 'choices' => [['name' => 'a', 'price' => 0]]]])['error'], 'maxChoices < 1');
        $this->assertNotNull(OptionGroupsInput::parse([['title' => 'X', 'maxChoices' => 11, 'choices' => [['name' => 'a', 'price' => 0]]]])['error'], 'maxChoices > 10');
        $this->assertNull(OptionGroupsInput::parse([['title' => 'X', 'choices' => [['name' => 'a', 'price' => -1]]]])['error'], 'a negative price is a discount, not an error');
        $this->assertNotNull(OptionGroupsInput::parse([['title' => 'X', 'choices' => [['name' => 'a', 'price' => '1e400']]]])['error'], 'non-finite price');
        $this->assertSame([], OptionGroupsInput::parse([])['groups']);
    }

    public function test_translations_require_default_name_and_allow_clearing_others(): void
    {
        $r = TranslationsInput::parse([self::EL => ['name' => ' Σουβλάκι ', 'description' => ' Χοιρινό '], self::EN => ['name' => '', 'description' => '']], self::LANGS, self::EL, true, true);
        $this->assertSame([], $r['errors']);
        $this->assertSame([self::EL => ['name' => 'Σουβλάκι', 'description' => 'Χοιρινό'], self::EN => ['name' => '', 'description' => null]], $r['translations']);

        $missing = TranslationsInput::parse([self::EN => ['name' => 'Souvlaki']], self::LANGS, self::EL, true, false);
        $this->assertArrayHasKey('name', $missing['errors']);

        $partial = TranslationsInput::parse([self::EN => ['name' => 'Souvlaki']], self::LANGS, self::EL, false, false);
        $this->assertSame([], $partial['errors']);
        $this->assertSame([self::EN => ['name' => 'Souvlaki', 'description' => null]], $partial['translations']);

        $emptyDefault = TranslationsInput::parse([self::EL => ['name' => '  ']], self::LANGS, self::EL, false, false);
        $this->assertArrayHasKey('name', $emptyDefault['errors'], 'default language can never be emptied');

        $unknown = TranslationsInput::parse([999999 => ['name' => 'x']], self::LANGS, self::EL, false, false);
        $this->assertArrayHasKey('translations', $unknown['errors'], 'a key that is present but matches no language is a 422, never a silent skip');
        $this->assertSame([], $unknown['translations']);

        $notAnId = TranslationsInput::parse(['el' => ['name' => 'x']], self::LANGS, self::EL, false, false);
        $this->assertArrayHasKey('translations', $notAnId['errors'], 'the old two-letter code is no longer a language');

        $long = TranslationsInput::parse([self::EL => ['name' => str_repeat('α', 129)]], self::LANGS, self::EL, false, false);
        $this->assertArrayHasKey('name', $long['errors']);
    }

    public function test_item_input_create_requires_price_and_default_name(): void
    {
        $r = ItemInput::parse(['translations' => [self::EL => ['name' => 'Μπύρα']], 'price' => '4.50', 'priceUnit' => 'item', 'printerIds' => ['3', 4]], self::LANGS, self::EL, true);
        $this->assertSame([], $r['errors']);
        $this->assertSame(4.5, $r['data']['price']);
        $this->assertSame(PriceUnit::item, $r['data']['priceUnit']);
        $this->assertSame([3, 4], $r['data']['printerIds']);
        $this->assertTrue($r['data']['isActive']);
        $this->assertTrue($r['data']['inStock']);
        $this->assertFalse($r['data']['isDrink']);
        $this->assertArrayNotHasKey('optionGroups', $r['data'], 'absent groups mean "use the section defaults"');

        $bad = ItemInput::parse(['translations' => [self::EN => ['name' => 'Beer']], 'price' => -1, 'priceUnit' => 'ton', 'availableQuantity' => -3, 'fiscalDepartment' => 'x', 'barcode' => str_repeat('1', 65)], self::LANGS, self::EL, true);
        foreach (['name', 'price', 'priceUnit', 'availableQuantity', 'fiscalDepartment', 'barcode'] as $field) {
            $this->assertArrayHasKey($field, $bad['errors'], $field);
        }
        $infinite = ItemInput::parse(['translations' => [self::EL => ['name' => 'Μπύρα']], 'price' => '1e400'], self::LANGS, self::EL, true);
        $this->assertArrayHasKey('price', $infinite['errors'], 'non-finite price');
    }

    public function test_item_input_update_is_partial(): void
    {
        $r = ItemInput::parse(['inStock' => false, 'optionGroups' => [], 'sectionId' => '12'], self::LANGS, self::EL, false);
        $this->assertSame([], $r['errors']);
        $this->assertSame(['inStock' => false, 'optionGroups' => [], 'sectionId' => 12], $r['data']);
    }

    public function test_section_input(): void
    {
        $r = SectionInput::parse(['translations' => [self::EL => ['name' => 'Ψητά']], 'printerIds' => [1], 'optionGroups' => [['title' => 'Sauce', 'choices' => [['name' => 'BBQ', 'price' => 0]]]]], self::LANGS, self::EL, true);
        $this->assertSame([], $r['errors']);
        $this->assertSame([self::EL => ['name' => 'Ψητά', 'description' => null]], $r['data']['translations']);
        // `printerIds` is an output-only derived field on a section: not read, so it never reaches the writer.
        $this->assertArrayNotHasKey('printerIds', $r['data']);
        $this->assertSame('Sauce', $r['data']['optionGroups'][0]['title']);
        $this->assertSame(1, $r['data']['optionGroups'][0]['maxChoices']);
        $this->assertFalse($r['data']['optionGroups'][0]['isRequired']);

        $bad = SectionInput::parse(['printerIds' => 'x'], self::LANGS, self::EL, true);
        $this->assertArrayHasKey('name', $bad['errors']);
        $this->assertArrayNotHasKey('printerIds', $bad['errors'], 'no shape complaint about a field nothing consumes');
        $this->assertArrayNotHasKey('printerIds', $bad['data'], 'whatever its shape, it is ignored like any unknown key');
    }

    public function test_malformed_translation_entries_and_array_values_are_rejected(): void
    {
        $r = TranslationsInput::parse([self::EN => 'Souvlaki'], self::LANGS, self::EL, false, false);
        $this->assertArrayHasKey('translations', $r['errors']);
        $this->assertSame([], $r['translations'], 'nothing is marked for deletion');

        $r = TranslationsInput::parse([self::EL => ['name' => ['x']]], self::LANGS, self::EL, true, true);
        $this->assertArrayHasKey('name', $r['errors']);

        $this->assertNotNull(OptionGroupsInput::parse([['title' => ['x'], 'choices' => [['name' => 'a', 'price' => 0]]]])['error']);
        $this->assertNotNull(OptionGroupsInput::parse([['title' => 'X', 'choices' => [['name' => ['a'], 'price' => 0]]]])['error']);

        $item = ItemInput::parse(['barcode' => ['1'], 'priceUnit' => ['kg']], self::LANGS, self::EL, false);
        $this->assertArrayHasKey('barcode', $item['errors']);
        $this->assertArrayHasKey('priceUnit', $item['errors']);
    }
}
