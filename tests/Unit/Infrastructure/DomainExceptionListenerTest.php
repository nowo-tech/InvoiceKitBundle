<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Unit\Infrastructure;

use Nowo\InvoiceKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\DocumentTamperedException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvoiceLockedException;
use Nowo\InvoiceKitBundle\Domain\Exception\IssuerIncompleteException;
use Nowo\InvoiceKitBundle\Domain\Exception\NotAvailableException;
use Nowo\InvoiceKitBundle\Domain\Exception\RateLimitedException;
use Nowo\InvoiceKitBundle\Domain\Exception\UnavailableException;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Http\DomainExceptionListener;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Throwable;

final class DomainExceptionListenerTest extends TestCase
{
    private function map(Throwable $e, string $route = 'nowo_invoice_kit_show', int $deny = 404): Throwable
    {
        $request = new Request();
        $request->attributes->set('_route', $route);
        $event = new ExceptionEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $e);
        (new DomainExceptionListener($deny))->onKernelException($event);

        return $event->getThrowable();
    }

    public function testMapping(): void
    {
        $cases = [
            [new NotAvailableException(), 404],
            [new AccessDeniedException(), 404],
            [new RateLimitedException('send', 5), 429],
            [new ConflictException(ConflictException::PDF_NOT_READY, 2), 409],
            [new ConflictException(ConflictException::STALE), 409],
            [new InvoiceLockedException(), 409],
            [new InvalidInputException([]), 422],
            [new IssuerIncompleteException([]), 422],
            [new UnavailableException(), 503],
            [new DocumentTamperedException(), 500],
        ];
        foreach ($cases as [$exception, $status]) {
            $mapped = $this->map($exception);
            self::assertInstanceOf(HttpException::class, $mapped);
            self::assertSame($status, $mapped->getStatusCode());
        }
        $forbidden = $this->map(new AccessDeniedException(), deny: 403);
        self::assertInstanceOf(HttpException::class, $forbidden);
        self::assertSame(403, $forbidden->getStatusCode());
        $limited = $this->map(new RateLimitedException('send', 5));
        self::assertInstanceOf(HttpException::class, $limited);
        self::assertSame(['Retry-After' => '5'], $limited->getHeaders());

        $other = new RuntimeException('x');
        self::assertSame($other, $this->map($other));
        $foreign = new NotAvailableException();
        self::assertSame($foreign, $this->map($foreign, 'host_route'));
    }
}
