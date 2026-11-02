<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\PrintQueue;

use Application\Http\JsonResponse;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * Why a queue write did nothing: the error answer, carried as a value.
 *
 * It is returned from the work of `QueueSupport::write()`, never thrown: an exception leaving `wrapInTransaction()`
 * closes the EntityManager, and the action still has to read the queue back to answer. A refusal always comes BEFORE
 * the first mutation, so rolling the transaction back (which releases the row locks) is all there is to undo.
 */
final class QueueRefusal
{
    /** @param array<string, string> $fields */
    private function __construct(
        private int $status,
        private string $code,
        private string $message,
        private array $fields = []
    ) {
    }

    public static function notFound(string $message = 'Η εργασία εκτύπωσης δεν βρέθηκε'): self
    {
        return new self(404, 'not_found', $message);
    }

    /** @param array<string, string> $fields the machine-readable state (`status`) beside the sentence */
    public static function conflict(string $message, array $fields = []): self
    {
        return new self(409, 'conflict', $message, $fields);
    }

    /** @param array<string, string> $fields */
    public static function invalid(array $fields): self
    {
        return new self(422, 'validation', 'Μη έγκυρα στοιχεία', $fields);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function respond(Response $response): Response
    {
        return JsonResponse::error($response, $this->status, $this->code, $this->message, $this->fields);
    }
}
