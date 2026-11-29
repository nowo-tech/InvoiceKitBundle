<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Api;

use Nowo\InvoiceKitBundle\Domain\Value\Currency;
use Nowo\InvoiceKitBundle\Domain\Value\SourceDocument;
use Nowo\InvoiceKitBundle\Domain\Value\SourceLine;
use Nowo\InvoiceKitBundle\Domain\Value\SourceRef;

/**
 * The JSON API over HTTP: headers, bodies, every route, replay and the PDF stream.
 */
final class ApiHttpTest extends ApiTestCase
{
    public function testDraftIssueSendLifecycle(): void
    {
        $c = $this->api();
        $b = $this->browser($c);
        $this->issuer($c);

        self::assertSame('INPUT_002', self::dig($this->json($b, 'POST', '/invoices', self::draftBody(), ['Idempotency-Key' => 'k1'], 'text/plain'), 'error', 'code'));
        self::assertSame(415, $b->getResponse()->getStatusCode());
        self::assertSame('INPUT_002', self::dig($this->json($b, 'POST', '/invoices', self::draftBody(), ['Idempotency-Key' => 'k1'], 'text/plain; x=application/json'), 'error', 'code'));
        self::assertSame(415, $b->getResponse()->getStatusCode());
        $b->request('POST', self::BASE . '/invoices', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => 'k1'], '[1');
        self::assertSame(422, $b->getResponse()->getStatusCode());
        self::assertSame('IDEMP_001', self::dig($this->json($b, 'POST', '/invoices', self::draftBody()), 'error', 'code'));

        $created = $this->json($b, 'POST', '/invoices', self::draftBody(), ['Idempotency-Key' => 'k1']);
        self::assertSame(201, $b->getResponse()->getStatusCode());
        $id      = self::dig($created, 'data', 'id') ?? '';
        $version = self::dig($created, 'data', 'version') ?? 0;
        self::assertIsString($id);
        self::assertIsInt($version);
        self::assertSame($created, $this->json($b, 'POST', '/invoices', self::draftBody(), ['Idempotency-Key' => 'k1']));
        self::assertSame('true', $b->getResponse()->headers->get('Idempotent-Replayed'));
        self::assertSame('IDEMP_002', self::dig($this->json($b, 'POST', '/invoices', ['lines' => []], ['Idempotency-Key' => 'k1']), 'error', 'code'));

        $list = $this->json($b, 'GET', '/invoices?series_key=default&series_key=other&lifecycle[]=draft&sort=number');
        self::assertSame(1, self::dig($list, 'meta', 'total'));
        self::assertSame('INPUT_001', self::dig($this->json($b, 'GET', '/invoices?sort=nope&=x'), 'error', 'code'));
        self::assertSame('Buyer SL', self::dig($this->json($b, 'GET', '/invoices/' . $id), 'data', 'customer', 'name'));
        self::assertSame('ACCESS_001', self::dig($this->json($b, 'GET', '/invoices/00000000-0000-7000-8000-000000000000'), 'error', 'code'));

        self::assertSame('VERSION_001', self::dig($this->json($b, 'PATCH', '/invoices/' . $id, ['payment_terms' => 'Net 30']), 'error', 'code'));
        self::assertSame('INV_001', self::dig($this->json($b, 'PATCH', '/invoices/' . $id, ['payment_terms' => 'Net 30'], ['If-Match' => '"999"']), 'error', 'code'));
        $updated = $this->json($b, 'PATCH', '/invoices/' . $id, ['payment_terms' => 'Net 30'], ['If-Match' => '"' . $version . '"']);
        $version = self::dig($updated, 'data', 'version') ?? 0;
        self::assertIsInt($version);

        self::assertSame('INV_002', self::dig($this->json($b, 'GET', '/invoices/' . $id . '/pdf'), 'error', 'code'));
        $series = $this->json($b, 'GET', '/series?type=invoice');
        self::assertSame('F2026-00001', self::dig($series, 'data', 0, 'next_number'));

        $issued = $this->json($b, 'POST', '/invoices/' . $id . '/issue', [], ['Idempotency-Key' => 'i1', 'If-Match' => (string) $version]);
        self::assertSame('F2026-00001', self::dig($issued, 'data', 'number'));
        self::assertSame('stored', self::dig($issued, 'data', 'pdf'));
        $replayed = $this->json($b, 'POST', '/invoices/' . $id . '/issue', [], ['Idempotency-Key' => 'i1', 'If-Match' => (string) $version]);
        self::assertSame('F2026-00001', self::dig($replayed, 'data', 'number'));
        self::assertSame('pending', self::dig($replayed, 'data', 'pdf'));

        $b->request('GET', self::BASE . '/invoices/' . $id . '/pdf');
        $response = $b->getResponse();
        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertStringContainsString('F2026-00001.pdf', (string) $response->headers->get('Content-Disposition'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));

        $totals = $this->json($b, 'GET', '/series/totals?series_key=default');
        self::assertSame(12100, self::dig($totals, 'data', 0, 'per_currency', 0, 'total'));

        $sent = $this->json($b, 'POST', '/invoices/' . $id . '/send', ['recipients' => ['buyer@example.com']], ['Idempotency-Key' => 's1']);
        self::assertSame(1, self::dig($sent, 'data', 'recipients'));
        $resent = $this->json($b, 'POST', '/invoices/' . $id . '/send', ['recipients' => ['buyer@example.com']], ['Idempotency-Key' => 's1']);
        self::assertSame('F2026-00001', self::dig($resent, 'data', 'number'));
        self::assertCount(1, $this->state($c)->mails);
        self::assertSame(['buyer@example.com'], self::dig($this->json($b, 'GET', '/invoices/' . $id), 'data', 'deliveries', 0, 'recipients'));
        self::assertSame(1, self::dig($this->json($b, 'GET', '/invoices?lifecycle[]=draft&lifecycle[]=issued&lifecycle[]=voided'), 'meta', 'total'));

        $other   = $this->json($b, 'POST', '/invoices', self::draftBody(), ['Idempotency-Key' => 'k2']);
        $otherId = self::dig($other, 'data', 'id') ?? '';
        self::assertIsString($otherId);
        $deleted = $this->json($b, 'DELETE', '/invoices/' . $otherId, null, ['If-Match' => self::str(self::dig($other, 'data', 'version'))]);
        self::assertTrue(self::dig($deleted, 'data', 'deleted') ?? false);
    }

    public function testSourcesAndRefusals(): void
    {
        $c                               = $this->api();
        $b                               = $this->browser($c);
        $state                           = $this->state($c);
        $state->sources['test.quote:q1'] = new SourceDocument(new SourceRef('test.quote', 'q1'), Currency::of('EUR'), 'Quote 1', [new SourceLine('Item', 10_000, 5_000, 210_000)], 6_050);
        $created                         = $this->json($b, 'POST', '/invoices', ['source' => 'test.quote:q1'] + self::draftBody(), ['Idempotency-Key' => 'q']);
        self::assertSame(201, $b->getResponse()->getStatusCode(), (string) json_encode($created));
        $ledger = $this->json($b, 'GET', '/sources/test.quote/q1/ledger');
        self::assertSame(6050, self::dig($ledger, 'data', 'source_total'));
        self::assertSame('ACCESS_001', self::dig($this->json($b, 'GET', '/sources/test.quote/none/ledger'), 'error', 'code'));

        // The default (session) authenticator: a missing permission of the person is answered with deny_status (404),
        // never with the token answer 403 TOKEN_001 (contract §14).
        $state->grants['amounts_view'] = false;
        self::assertSame('ACCESS_002', self::dig($this->json($b, 'GET', '/invoices'), 'error', 'code'));
        self::assertSame(404, $b->getResponse()->getStatusCode());
        $state->grants = ['view' => true, 'issue' => false, 'manage' => false, 'amounts_view' => true];
        self::assertSame('ACCESS_002', self::dig($this->json($b, 'POST', '/invoices', self::draftBody(), ['Idempotency-Key' => 'v1']), 'error', 'code'));
        self::assertSame(404, $b->getResponse()->getStatusCode());
        $state->grants = [];
        self::assertSame('ACCESS_002', self::dig($this->json($b, 'GET', '/invoices'), 'error', 'code'));
        self::assertSame(404, $b->getResponse()->getStatusCode());
        $state->grants = ['view' => true, 'issue' => true, 'manage' => true, 'amounts_view' => true];
        $state->tenant = null;
        self::assertSame('ACCESS_001', self::dig($this->json($b, 'GET', '/invoices'), 'error', 'code'));
        $state->tenant = 'default';
        $state->gate   = false;
        $this->json($b, 'GET', '/invoices');
        self::assertSame(404, $b->getResponse()->getStatusCode());
    }

    public function testDenyStatusAnswersAMissingPermission(): void
    {
        $c                      = $this->api(['security' => ['deny_status' => 403]]);
        $b                      = $this->browser($c);
        $state                  = $this->state($c);
        $state->grants['issue'] = false;
        self::assertSame('ACCESS_002', self::dig($this->json($b, 'POST', '/invoices', self::draftBody(), ['Idempotency-Key' => 'd1']), 'error', 'code'));
        self::assertSame(403, $b->getResponse()->getStatusCode());
        $this->json($b, 'GET', '/invoices');
        self::assertSame(200, $b->getResponse()->getStatusCode());
    }

    public function testEmptyBodyIsAnEmptyObject(): void
    {
        $b = $this->browser($this->api());
        $b->request('POST', self::BASE . '/invoices', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => 'e'], '');
        self::assertSame(201, $b->getResponse()->getStatusCode());
    }
}
