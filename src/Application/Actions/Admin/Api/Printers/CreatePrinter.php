<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Printers;

use Application\Http\JsonResponse;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /admin/api/printers`: add a printer (spec 2026-10-30-printers-page-design 1.4, 1.6).
 *
 * It replaces `/admin/printers/create`, which was a 500 on every submission: that action called
 * `Printer::setHasReceiptPrinter()`, which assigned a dynamic property, so the typed `isReceiptPrinter` stayed
 * uninitialised and Doctrine sent NULL into `is_receipt_printer NOT NULL`. It also hard-coded `'0.0.0.0'` as the
 * address of every printer it made. Both are fixed here, and both are fixed in `PrinterInput`, which is the one
 * place either boolean or the address is written.
 *
 * Nothing but the printer row is written: no routing, no queue. A new printer prints nothing until a category is
 * routed to it on the routing tab, which is the honest state and what the card says.
 */
final class CreatePrinter
{
    public function __construct(
        private PrinterApiSupport $support,
        private ListPrinters $list
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }

        ['data' => $data, 'errors' => $errors] = PrinterInput::parse($body, true);
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        // A taken name is a 409 and never a 500 from the unique index. That index exists only because the
        // liveness migration added it -- the entity claimed `unique: true` with no index behind it -- so until
        // then a duplicate was silently allowed, and two printers of one name share a queue by definition.
        if ($this->support->printers()->findOneBy(['name' => $data['name']]) !== null) {
            return JsonResponse::error($response, 409, 'conflict', PrinterInput::NAME_TAKEN, ['name' => PrinterInput::NAME_TAKEN]);
        }

        $printer = PrinterInput::create($data);
        $this->support->em()->persist($printer);
        try {
            $this->support->flush();
        } catch (UniqueConstraintViolationException) {
            // The race the lookup above cannot close: a printer added on another screen between it and this
            // insert. The only unique column this endpoint writes is `name`, so there is nothing else this could
            // be about. A failed flush has closed the unit of work, so the answer carries no refreshed list.
            return JsonResponse::error($response, 409, 'conflict', PrinterInput::NAME_TAKEN, ['name' => PrinterInput::NAME_TAKEN]);
        }

        return JsonResponse::ok($response, $this->list->payload() + ['printerId' => $printer->getId()], 201);
    }
}
