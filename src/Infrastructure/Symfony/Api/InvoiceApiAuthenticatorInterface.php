<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Api;

use Nowo\InvoiceKitBundle\Api\InvoiceApiPrincipal;
use Symfony\Component\HttpFoundation\Request;

/**
 * Who calls the JSON API (`api.http.authenticator`): the host turns a request (a bearer token, the session) into a
 * principal, or null (404 `ACCESS_001`). Default: the signed-in user with a grant built from the access checker (level
 * view / issue / manage, the amounts tick with `amounts_view`, destructive and fiscal with `issue`), every tenant in
 * reach. Asked per request; keep nothing.
 */
interface InvoiceApiAuthenticatorInterface
{
    /**
     * The principal of the request.
     */
    public function authenticate(Request $request): ?InvoiceApiPrincipal;
}
