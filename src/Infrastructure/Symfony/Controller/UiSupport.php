<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Controller;

use Nowo\InvoiceKitBundle\Domain\Exception\ConflictException;
use Nowo\InvoiceKitBundle\Domain\Exception\InvalidInputException;
use Nowo\InvoiceKitBundle\Domain\Exception\IssuerIncompleteException;
use Nowo\InvoiceKitBundle\Infrastructure\Symfony\Port\TranslatorTexts;
use Nowo\UiKitBundle\View\Label;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormTypeInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

use function implode;
use function is_string;
use function preg_match;
use function str_replace;

/**
 * Shared helpers of the kit's pages: rendering, forms, URLs, translated flashes, the action CSRF token and the mapping of
 * domain refusals onto forms. Stateless (the request is always an argument).
 */
final readonly class UiSupport
{
    /** Translation domain of the pages. */
    public const DOMAIN = TranslatorTexts::DOMAIN;

    /** CSRF token id of the POST actions without a form (delete). */
    public const ACTION_TOKEN = 'nowo_invoice_kit_action';

    /**
     * Wires the collaborators.
     */
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private CsrfTokenManagerInterface $csrf,
        private ?string $layout = null,
    ) {
    }

    /**
     * A translatable label of the kit's domain.
     *
     * @param array<string, int|string> $params
     */
    public static function label(string $key, array $params = []): Label
    {
        return new Label($key, self::DOMAIN, $params);
    }

    /**
     * A translated text of the kit's domain.
     *
     * @param array<string, int|string> $params
     */
    public function trans(string $key, array $params = []): string
    {
        return $this->translator->trans($key, $params, self::DOMAIN);
    }

    /**
     * Renders a template.
     *
     * @param array<string, mixed> $context
     */
    public function render(string $template, array $context, int $status = Response::HTTP_OK): Response
    {
        return new Response($this->twig->render($template, $context), $status);
    }

    /**
     * The host's layout of the pages (null: UiKit's).
     */
    public function layout(): ?string
    {
        return $this->layout;
    }

    /**
     * A URL of a route.
     *
     * @param array<string, mixed> $params
     */
    public function url(string $route, array $params = []): string
    {
        return $this->urls->generate($route, $params);
    }

    /**
     * A 303 redirect to a route.
     *
     * @param array<string, mixed> $params
     */
    public function redirect(string $route, array $params = []): RedirectResponse
    {
        return new RedirectResponse($this->url($route, $params), Response::HTTP_SEE_OTHER);
    }

    /**
     * Adds a translated flash.
     *
     * @param array<string, int|string> $params
     */
    public function flash(Request $request, string $type, string $key, array $params = []): void
    {
        $session = $request->hasSession() ? $request->getSession() : null;
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $this->trans($key, $params));
        }
    }

    /**
     * A named form.
     *
     * @param class-string<FormTypeInterface<mixed>> $type
     * @param array<string, mixed>|null $data
     * @param array<string, mixed> $options
     *
     * @return FormInterface<mixed>
     */
    public function form(string $type, ?array $data, array $options, string $name): FormInterface
    {
        return $this->forms->createNamed($name, $type, $data, $options);
    }

    /**
     * The current action CSRF token.
     */
    public function actionToken(): string
    {
        return $this->csrf->getToken(self::ACTION_TOKEN)->getValue();
    }

    /**
     * Refuses a POST action without the action token (400).
     */
    public function checkToken(Request $request): void
    {
        $token = $request->request->get('_token');
        if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken(self::ACTION_TOKEN, $token))) {
            throw new BadRequestHttpException('Invalid CSRF token.');
        }
    }

    /**
     * Copies a domain refusal onto a form: input errors on their fields (`lines.2.quantity` → the form, with the line
     * number), a missing issuer list, a conflict as a form error.
     *
     * @param FormInterface<mixed> $form
     * @param array<string, string> $fields domain field => form child
     */
    public function errors(FormInterface $form, InvalidInputException|ConflictException|IssuerIncompleteException $e, array $fields = []): void
    {
        if ($e instanceof ConflictException) {
            $form->addError(new FormError($this->trans('conflict.' . $e->conflictCode)));

            return;
        }
        if ($e instanceof IssuerIncompleteException) {
            $missing = [];
            foreach ($e->missing as $field) {
                $missing[] = $this->trans('issuer.field.' . $field);
            }
            $form->addError(new FormError($this->trans('error.issuer_incomplete', ['%fields%' => implode(', ', $missing)])));

            return;
        }
        foreach ($e->errors as $field => $key) {
            $name    = $fields[$field] ?? str_replace('.', '_', $field);
            $message = preg_match('/\Alines\.(\d+)\./', $field, $m) === 1 ? $this->trans('error.on_line', ['%line%' => (int) $m[1] + 1, '%error%' => $this->trans($key)]) : $this->trans($key);
            if ($form->has($name)) {
                $form->get($name)->addError(new FormError($message));
            } else {
                $form->addError(new FormError($message));
            }
        }
    }
}
