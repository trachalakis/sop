<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Printer;

final class PrinterRefSerializer
{
    public static function toArray(Printer $printer): array
    {
        return ['id' => $printer->getId(), 'name' => $printer->getName()];
    }

    public static function collection(iterable $printers): array
    {
        $out = [];
        foreach ($printers as $printer) {
            $out[] = self::toArray($printer);
        }
        return $out;
    }
}
