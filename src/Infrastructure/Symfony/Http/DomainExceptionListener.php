<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Http;

use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\DocumentTamperedException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvoiceLockedException;
use Nowo\InvoiceKitBundle\Domain\Exception\IssuerIncompleteException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Exception\RateLimitedException;
use Nowo\InvoiceKitBundle\Domain\Exception\UnavailableException;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function is_string;
use function str_starts_with;

/**
 * Turns the kit's domain exceptions on its own pages (routes `nowo_invoice_kit_*`) into HTTP errors the host renders
 * with its error pages: 404 (not available), `security.deny_status` (denied, Q-IK-20), 409 (conflicts; `Retry-After`
 * when given), 422 (invalid input, incomplete issuer), 429 + `Retry-After` (rate limits), 503 (unavailable), 500 (a
 * tampered document). Lock conflicts (`CONFLICT_001` / `CONFLICT_002`) are transaction-doctrine's responder's.
 * Stateless.
 */
final readonly class DomainExceptionListener
{
    /**
     * Wires the deny status.
     */
    public function __construct(private int $denyStatus = 404)
    {
    }

    /**
     * `kernel.exception` listener.
     */
    public function onKernelException(ExceptionEvent $event): void
    {
        $route = $event->getRequest()->attributes->get('_route');
        if (!is_string($route) || !str_starts_with($route, 'nowo_invoice_kit_')) {
            return;
        }
        $e      = $event->getThrowable();
        $mapped = match (true) {
            $e instanceof NotAvailableException                                          => new HttpException(404, 'Not Found', $e),
            $e instanceof AccessDeniedException                                          => new HttpException($this->denyStatus, $this->denyStatus === 403 ? 'Forbidden' : 'Not Found', $e),
            $e instanceof RateLimitedException                                           => new HttpException(429, 'Too Many Requests', $e, ['Retry-After' => (string) $e->retryAfter]),
            $e instanceof ConflictException                                              => new HttpException(409, 'Conflict', $e, $e->retryAfter === null ? [] : ['Retry-After' => (string) $e->retryAfter]),
            $e instanceof InvoiceLockedException                                         => new HttpException(409, 'Conflict', $e),
            $e instanceof InvalidInputException, $e instanceof IssuerIncompleteException => new HttpException(422, 'Unprocessable Content', $e),
            $e instanceof UnavailableException                                           => new HttpException(503, 'Service Unavailable', $e),
            $e instanceof DocumentTamperedException                                      => new HttpException(500, 'Internal Server Error', $e),
            default                                                                      => null,
        };
        if ($mapped instanceof HttpException) {
            $event->setThrowable($mapped);
        }
    }
}
