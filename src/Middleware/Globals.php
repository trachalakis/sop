<?php

declare(strict_types=1);

namespace Middleware;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Settings\Settings;
use Domain\Repositories\PrintJobsRepository;
use Domain\Repositories\ScansRepository;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Psr\Http\Server\MiddlewareInterface;
use Slim\Psr7\Response;
use Slim\Views\Twig;

final class Globals implements MiddlewareInterface
{
	public function __construct(
        private Settings $settings,
        private Twig $twig,
        private PrintJobsRepository $printJobs,
        private ScansRepository $scans
    ) { }

    public function process(Request $request, RequestHandler $handler): Response
    {
        $this->twig->offsetSet('siteName', $this->settings->get('siteName'));
        $this->twig->offsetSet('appMode', $this->settings->get('appMode'));
        $this->twig->offsetSet('currentUser', $_SESSION['user'] ?? null);

        if (self::rendersTheShell($request->getUri()->getPath())) {
            $this->twig->offsetSet('printQueueBadge', $this->printQueueBadge());
            $this->twig->offsetSet('attendanceBadge', $this->attendanceBadge());
        }

        $response = $handler->handle($request);
        return $response;
    }

    /**
     * Whether a request can render the back-office sidebar, which is the only place the print-queue and Who's-working badges show.
     *
     * The JSON API (the Print queue page polls it every few seconds), the GraphQL endpoint (the waiter apps poll it) and
     * everything outside `/admin` -- the two Epson device endpoints included -- render no sidebar, so none of them may
     * pay for a count it would throw away. The test is on whole path segments: `/administrator` is not `/admin`.
     */
    public static function rendersTheShell(string $path): bool
    {
        if ($path !== '/admin' && !str_starts_with($path, '/admin/')) {
            return false;
        }

        foreach (['/admin/api', '/admin/graph-ql'] as $notShell) {
            if ($path === $notShell || str_starts_with($path, $notShell . '/')) {
                return false;
            }
        }

        return true;
    }

    /**
     * The sidebar badge: pending plus failed, red when any failed (spec 2026-11-02-print-queue-page 1.1). Null for an
     * empty queue, so the template renders nothing rather than a zero.
     *
     * @return array{count: int, hasFailed: bool}|null
     */
    private function printQueueBadge(): ?array
    {
        $counts = $this->printJobs->badgeCounts();
        $count = $counts['pending'] + $counts['failed'];

        return $count === 0 ? null : ['count' => $count, 'hasFailed' => $counts['failed'] > 0];
    }

    /**
     * The Who's-working sidebar badge: how many people are on shift now. Informational, so it carries no `hasFailed`;
     * null when nobody is, so the template renders nothing rather than a zero.
     *
     * @return array{count: int}|null
     */
    private function attendanceBadge(): ?array
    {
        $count = $this->scans->countOnShiftNow(HoursSupport::now());

        return $count > 0 ? ['count' => $count] : null;
    }
}
