<?php

declare(strict_types=1);

namespace Application\Services;

use Doctrine\ORM\EntityManager;
use Domain\Entities\PoString;
use Domain\Services\DefaultLanguage;

/**
 * Resolves a label (the Greek source text written in a template) to its translation in the current language.
 *
 * A miss returns the label itself, so an empty store, a missing translation and an uncatalogued label all render
 * exactly what the template says. The `|_` Twig filter calls translate().
 *
 * The catalogue is loaded once, on the first translate(): constructing a Translator costs nothing, so requests
 * that render no `|_` never touch the string store. It is one scalar read of (label, translation) for the current
 * language, never entities, and an inactive string still resolves (deactivation is bookkeeping, not a kill switch).
 * The map lives as long as this instance, which is one request in production.
 */
final class Translator
{
    /** @var array<string, string>|null label => translation for the current language; null until first use */
    private ?array $catalogue = null;

    public function __construct(
        private DefaultLanguage $defaultLanguage,
        private EntityManager $em,
    ) {
    }

    /**
     * The one place whitespace in a label is normalised: the filter, translate() and the catalogue sync all go
     * through here, so a label written across two lines in a template is the same key everywhere.
     *
     * The implementation sits on PoString, which also normalises in its label setter — the unique index is on the
     * raw column, so the stored label and this lookup key have to be the same string.
     */
    public static function normalise(string $label): string
    {
        return PoString::normaliseLabel($label);
    }

    public function translate(string $label): string
    {
        $label = self::normalise($label);

        return $this->catalogue()[$label] ?? $label;
    }

    /**
     * Sub-project 3 adds a per-person language preference. This method is the seam: it is the only place that
     * decides which language is current, and it must keep answering with a languages ROW, not a two-letter code,
     * because pt_PT and pt_BR share 'pt' and po_string_translations points at the row.
     *
     * @return array<string, string>
     */
    private function catalogue(): array
    {
        if ($this->catalogue !== null) {
            return $this->catalogue;
        }

        $language = $this->defaultLanguage->language();
        if ($language === null) {
            return $this->catalogue = [];
        }

        $rows = $this->em->createQuery(
            'SELECT s.label AS label, t.translation AS translation
             FROM Domain\Entities\PoStringTranslation t
             JOIN t.poString s
             WHERE IDENTITY(t.language) = :language'
        )->setParameter('language', $language->getId())->getScalarResult();

        $catalogue = [];
        foreach ($rows as $row) {
            // The catalogue means "translations that are usable": a blank one would render an empty label where
            // the design guarantees today's Greek. And the stored label is normalised here, so an un-normalised
            // po_strings.label is reachable rather than silently dead.
            if (trim($row['translation']) === '') {
                continue;
            }
            $catalogue[self::normalise($row['label'])] = $row['translation'];
        }

        return $this->catalogue = $catalogue;
    }
}
