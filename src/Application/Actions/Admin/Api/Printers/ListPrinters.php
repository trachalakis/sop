<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Printers;

use Application\Http\JsonResponse;
use Application\Serializers\PrinterSerializer;
use Application\Services\PrinterEndpointKey;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/printers`: every printer with its honest status, what it prints and what is queued for it, plus
 * the one fact about the server the cards cannot derive (spec 2026-10-30-printers-page-design 1.2).
 *
 * It takes no parameters. The page's `?tab=&printer=&menu=` is the Vue section's own URL state -- which card is
 * open, which tab -- and selects nothing from the server, so one payload serves every address and the first paint
 * (`Admin\Printers`, which embeds `payload()`) cannot differ from a later read.
 *
 * `endpointKeyed` is the only thing here that is not about a printer, and it is here because nothing else carries
 * it. When `PRINTER_ENDPOINT_KEY` is set on the server but missing from one device's two configured URLs, that
 * printer never polls: it reads `neverSeen` for ever and every test page for it sits queued, which no other figure
 * on this page can tell apart from a real outage. The page says so, so this says so.
 *
 * Cost is two statements per printer -- the inverse routing lookup and the queue counts -- plus the one that lists
 * them. Four printers is four printers; nothing here grows with the 859 routing rows or the queue's size.
 */
final class ListPrinters
{
    public function __construct(private PrinterApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->payload());
    }

    /** @return array{printers: list<array>, endpointKeyed: bool} */
    public function payload(): array
    {
        // One instant for the whole list, so two printers an eyeblink apart cannot be judged against two clocks.
        $now = $this->support->now();
        $default = $this->support->defaultLanguage();

        $printers = [];
        foreach ($this->support->allByName() as $printer) {
            $printers[] = PrinterSerializer::toArray(
                $printer,
                $now,
                // Asked for every printer, bill ones included: whether a `bill` printer shows its categories or
                // the fixed bill line is the serializer's rule, and asking it here as well would be a second copy
                // of that rule in the one place a reader would not look for it.
                $this->support->routing()->sectionsForPrinter($printer),
                $this->support->jobs()->countFor($printer->getName()),
                $default
            );
        }

        return [
            'printers' => $printers,
            'endpointKeyed' => PrinterEndpointKey::isConfigured(),
        ];
    }
}
