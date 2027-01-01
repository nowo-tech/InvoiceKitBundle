<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Tests\Integration\Ui;

use Closure;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\InvoiceKitBundle\Application\Input\DraftInput;
use Nowo\InvoiceKitBundle\Application\Input\DraftLineInput;
use Nowo\InvoiceKitBundle\Application\Input\RectificationInput;
use Nowo\InvoiceKitBundle\Application\InvoiceDraftServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceIssuerServiceInterface;
use Nowo\InvoiceKitBundle\Application\InvoiceReaderInterface;
use Nowo\InvoiceKitBundle\Application\RectificationServiceInterface;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationCause;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Nowo\InvoiceKitBundle\Domain\Model\Invoice;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceFilter;
use Nowo\InvoiceKitBundle\Domain\Read\SeriesUsage;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceId;
use Nowo\InvoiceKitBundle\Domain\Value\InvoiceSeries;
use Nowo\InvoiceKitBundle\Domain\Value\PostalAddress;
use Nowo\InvoiceKitBundle\Domain\Value\TaxId;
use Nowo\InvoiceKitBundle\Tests\Fixtures\TestSeriesProvider;
use Nowo\InvoiceKitBundle\Tests\Integration\Kernel\Host;
use Nowo\UiKitBundle\Test\FilterBarNames;
use Nowo\UiKitBundle\Test\FilterBarNamesAssertions;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DomCrawler\Crawler;

use function array_diff;
use function array_map;
use function array_unique;
use function array_values;
use function http_build_query;
use function implode;
use function is_bool;
use function preg_match;
use function range;
use function sprintf;
use function str_repeat;
use function substr;
use function trim;

/**
 * The filter bar of the invoice list: every field says what it filters, with the host's labels above the fields and
 * with the names inside them, in the 7 languages; the URL parameters of 0.5.0 keep working; and a value that cannot be
 * read shows its error and no rows, never a wider list.
 */
final class InvoiceFiltersTest extends UiTestCase
{
    use FilterBarNamesAssertions;

    private const VISIBLE = ['q', 'type', 'lifecycle', 'payment', 'from', 'to'];

    private const FOLDED = ['delivery', 'series_key', 'currency', 'sort', 'direction'];

    /**
     * @return iterable<string, array{string}>
     */
    public static function looks(): iterable
    {
        yield 'labels above' => ['above'];
        yield 'names inside' => ['inside'];
    }

    public function testEveryFieldNamesItselfInsideInEveryLanguage(): void
    {
        $b = $this->look('inside');
        $this->issued();
        $this->assertFilterFieldNamesInEveryLocale(fn (string $locale): string => $this->html($b, '/invoices', $locale));
        // Filled in too, with a one-line field that has a value and a field that has an error.
        $this->assertFilterFieldNamesInEveryLocale(fn (string $locale): string => $this->html($b, '/invoices?q=x&from=bad&type=invoice&series_key[]=default&direction=asc&per_page=50', $locale));
    }

    public function testEveryFieldHasItsLabelAndItsOwnTextWithLabelsAbove(): void
    {
        $b = $this->look('above');
        $this->issued();
        foreach (FilterBarNames::LOCALES as $locale) {
            $page  = $this->page($b, '/invoices', $locale);
            $texts = [];
            foreach ([...self::VISIBLE, 'delivery', 'currency', 'sort', 'direction', 'per_page'] as $name) {
                $label = $page->filter('form[data-nowo-ui-filters] label[for="' . $name . '"]');
                self::assertCount(1, $label, $locale . ' ' . $name);
                $texts[] = trim($label->text());
                if ($name !== 'per_page') {
                    self::assertStringNotContainsString('visually-hidden', (string) $label->attr('class'), $name);
                }
            }
            foreach (['type', 'lifecycle', 'delivery', 'payment'] as $name) {
                $texts[] = $page->filter('#' . $name . ' option')->first()->text();
            }
            self::assertSame($texts, array_values(array_unique($texts)), $locale);
            foreach ($texts as $text) {
                self::assertSame(0, preg_match('/^list\./', $text), $locale . ' ' . $text);
            }
        }
    }

    #[DataProvider('looks')]
    public function testMainFieldsShowAndTheOthersFold(string $look): void
    {
        $b = $this->look($look);
        $this->issued();
        $page = $this->page($b, '/invoices');
        foreach (self::VISIBLE as $name) {
            self::assertCount(1, $page->filter('form [name="' . $name . '"]'), $name);
            self::assertCount(0, $page->filter('details[data-nowo-ui-filters-more] [name="' . $name . '"]'), $name);
        }
        foreach (self::FOLDED as $name) {
            self::assertGreaterThan(0, $page->filter('details[data-nowo-ui-filters-more] [name^="' . $name . '"]')->count(), $name);
        }
        // Closed and without a count while no folded filter is set: the default order is not a filter.
        self::assertNull($this->more($page)->attr('open'));
        self::assertCount(0, $page->filter('[data-nowo-ui-filters-more-count]'));
        self::assertSame(['25 per page'], $page->filter('.nowo-ui-filters__pager option[selected]')->each(static fn (Crawler $o): string => $o->text()));
        self::assertSame('date', $page->filter('#from')->attr('type'));
        // What the browser sends from the untouched form is still no filter.
        $page = $b->submit($page->filter('form[data-nowo-ui-filters]')->form());
        self::assertNull($this->more($page)->attr('open'));
        self::assertCount(0, $page->filter('[data-nowo-ui-filters-more-count]'));
    }

    #[DataProvider('looks')]
    public function testAnActiveFoldedFilterIsNoticed(string $look): void
    {
        $b = $this->look($look);
        $this->issued();
        $page = $this->page($b, '/invoices?delivery=not_sent&series_key[]=default');
        self::assertNotNull($this->more($page)->attr('open'));
        self::assertSame('2', $page->filter('[data-nowo-ui-filters-more-count] [aria-hidden]')->text());
        // The order of a column header does not unfold the filters and is not counted, neither the column nor the direction.
        $page = $this->page($b, '/invoices?sort=number&direction=asc');
        self::assertNull($this->more($page)->attr('open'));
        self::assertCount(0, $page->filter('[data-nowo-ui-filters-more-count]'));
        self::assertSame('number', $page->filter('#sort option[selected]')->attr('value'));
        self::assertSame('asc', $page->filter('#direction option[selected]')->attr('value'));
        // An error in a folded field does, also in the order.
        self::assertNotNull($this->more($this->page($b, '/invoices?sort=nope'))->attr('open'));
    }

    #[DataProvider('looks')]
    public function testOldLinksKeepWorking(string $look): void
    {
        $b = $this->look($look);
        $this->issued();
        $page = $this->page($b, '/invoices?q=Buyer&type=invoice&lifecycle=issued&delivery=not_sent&payment=unpaid&series_key%5B%5D=default&from=2026-01-01&to=2099-12-31&currency=EUR&sort=number&direction=asc&per_page=10&page=1');
        self::assertStringContainsString('F2026-00001', $page->text());
        self::assertSame('2026-01-01', $page->filter('#from')->attr('value'));
        self::assertSame('2099-12-31', $page->filter('#to')->attr('value'));
        self::assertNotNull($page->filter('input[name="series_key[]"][value="default"]')->attr('checked'));
        // Empty parameters, as the form sends them, and a period without that invoice.
        self::assertStringContainsString('F2026-00001', $this->page($b, '/invoices?q=&type=&lifecycle=&delivery=&payment=&from=&to=&currency=&sort=created_at&direction=desc&per_page=25')->text());
        self::assertStringNotContainsString('F2026-00001', $this->page($b, '/invoices?to=2001-12-31')->text());
        // The form writes the same parameters back.
        $form = $page->filter('form[data-nowo-ui-filters]')->form();
        self::assertSame(['q' => 'Buyer', 'type' => 'invoice', 'lifecycle' => 'issued', 'payment' => 'unpaid', 'from' => '2026-01-01', 'to' => '2099-12-31', 'delivery' => 'not_sent', 'series_key' => ['default'], 'currency' => 'EUR', 'sort' => 'number', 'direction' => 'asc', 'per_page' => '10'], $this->sorted($form->getPhpValues()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unreadable(): iterable
    {
        yield 'a date that is not one' => ['from=bad', 'from'];
        yield 'a day that does not exist' => ['to=2026-02-30', 'to'];
        yield 'a year over 9999' => ['from=12026-01-01', 'from'];
        yield 'a year of two digits' => ['from=26-01-01', 'from'];
        yield 'a year of three digits' => ['from=026-01-01', 'from'];
        yield 'the year 0' => ['from=0000-01-01', 'from'];
        yield 'a date and more text' => ['from=2026-01-01xyz', 'from'];
        yield 'a date and a time' => ['from=2026-01-01T00:00', 'from'];
        yield 'a date and a new line' => ['from=2026-01-01%0A', 'from'];
        yield 'a date without its zeros' => ['from=2026-2-3', 'from'];
        yield 'a date with a sign' => ['from=2026-%2B1-01', 'from'];
        yield 'a date as a list' => ['from[]=2026-01-01', 'from'];
        yield 'a type that does not exist' => ['type=gone', 'type'];
        yield 'a status as a list' => ['lifecycle[]=issued', 'lifecycle'];
        yield 'a delivery that does not exist' => ['delivery=gone', 'delivery'];
        yield 'a payment that does not exist' => ['payment=gone', 'payment'];
        yield 'a series no longer in use' => ['series_key[]=gone', 'series_key'];
        yield 'one of two series no longer in use' => ['series_key[]=default&series_key[]=gone', 'series_key'];
        yield 'a series that is not a list' => ['series_key=default', 'series_key'];
        yield 'a text as a list' => ['q[]=x', 'q'];
        yield 'a text over 100 characters' => ['q=' . str_repeat('x', 101), 'q'];
        yield 'a currency that is not three letters' => ['currency=euro', 'currency'];
        yield 'a currency that is not text' => ['currency=%FF', 'currency'];
        yield 'a currency as a list' => ['currency[]=EUR', 'currency'];
    }

    #[DataProvider('unreadable')]
    public function testAnUnreadableValueShowsItsErrorAndNoRows(string $query, string $field): void
    {
        foreach (['above', 'inside'] as $look) {
            $b = $this->look($look);
            $this->issued();
            $page = $this->page($b, '/invoices?' . $query);
            self::assertStringNotContainsString('F2026-00001', $page->text(), $look);
            self::assertStringContainsString('Some filters are not valid', $page->text(), $look);
            self::assertNotSame([], $this->errors($page, $field, $look), $look);
            self::assertSame([], $look === 'inside' ? self::filterBarNames()->problems($page->html()) : [], $look);
            if (preg_match('/^(delivery|series_key|currency)/', $query) === 1) {
                self::assertNotNull($this->more($page)->attr('open'), $look);
            }
        }
    }

    #[DataProvider('looks')]
    public function testEveryUnreadableFilterIsMarkedAtOnce(string $look): void
    {
        $b = $this->look($look);
        $this->issued();
        $page = $this->page($b, '/invoices?' . http_build_query(['q' => str_repeat('x', 101), 'type' => 'gone', 'from' => 'bad', 'to' => '26-01-01', 'series_key' => ['gone'], 'currency' => 'euro']));
        foreach (['q', 'type', 'from', 'to', 'series_key', 'currency'] as $field) {
            self::assertCount(1, $this->errors($page, $field, $look), $field);
        }
        self::assertSame([], $this->errors($page, 'payment', $look));
        self::assertStringNotContainsString('F2026-00001', $page->text());
    }

    #[DataProvider('looks')]
    public function testAnUnknownOrderOrPageSizeShowsItsErrorAndTheDefaultInUse(string $look): void
    {
        $b = $this->look($look);
        $this->issued();
        foreach (['sort=nope' => ['sort', 'created_at'], 'direction=up' => ['direction', 'desc'], 'per_page=7' => ['per_page', '25']] as $query => [$field, $used]) {
            $page = $this->page($b, '/invoices?' . $query);
            self::assertStringContainsString('F2026-00001', $page->text(), $query);
            self::assertNotSame([], $this->errors($page, $field, $look), $query);
            self::assertSame([$used], $page->filter('#' . $field . ' option[selected]')->each(static fn (Crawler $o): string => (string) $o->attr('value')), $query);
        }
        // An empty one is the default too, without an error.
        $page = $this->page($b, '/invoices?sort=&direction=&per_page=');
        foreach (['sort' => 'created_at', 'direction' => 'desc', 'per_page' => '25'] as $field => $used) {
            self::assertSame($used, $page->filter('#' . $field . ' option[selected]')->attr('value'));
            self::assertSame([], $this->errors($page, $field, $look), $field);
        }
    }

    public function testACurrencyInSmallLettersIsRead(): void
    {
        $b = $this->look('inside');
        $this->issued();
        $page = $this->page($b, '/invoices?currency=eur');
        self::assertStringContainsString('F2026-00001', $page->text());
        self::assertSame([], $this->errors($page, 'currency', 'inside'));
        self::assertStringNotContainsString('F2026-00001', $this->page($b, '/invoices?currency=usd')->text());
    }

    public function testAnEmptySeriesIsNoFilter(): void
    {
        $b = $this->look('inside');
        foreach (['series_key=', 'series_key[]='] as $query) {
            self::assertCount(0, $this->page($b, '/invoices?' . $query)->filter('details[data-nowo-ui-filter-choices]'), $query);
        }
        $this->issued();
        foreach (['series_key=', 'series_key[]='] as $query) {
            $page = $this->page($b, '/invoices?' . $query);
            self::assertStringContainsString('F2026-00001', $page->text(), $query);
            self::assertSame([], $this->errors($page, 'series_key', 'inside'), $query);
        }
    }

    public function testTheSeriesOfEveryDocumentTypeCanBeChosen(): void
    {
        $b                             = $this->ui(['series' => ['provider' => TestSeriesProvider::class]], $this->host('inside'));
        $this->state($this->c)->series = [
            new InvoiceSeries(DocumentType::Invoice, 'shop', 'Shop', 'S{NUM}'),
            new InvoiceSeries(DocumentType::Rectifying, 'credit', 'Credit notes', 'R{NUM}'),
            new InvoiceSeries(DocumentType::Rectifying, 'shop', 'Shop credit notes', 'SR{NUM}'),
            new InvoiceSeries(DocumentType::Proforma, 'offer', 'Offers', 'P{NUM}'),
        ];
        $drafts = $this->service($this->c, InvoiceDraftServiceInterface::class);
        // Only a pro-forma: the field is there, and the filter finds it.
        $drafts->createBlank(new DraftInput(customer: new CustomerSnapshot('Offer Buyer', new PostalAddress('ES', 'Calle 1', null, '28001', 'Madrid'), new TaxId('B12345674', 'ES')), seriesKey: 'offer', lines: [new DraftLineInput('A', 10_000, 100, 210_000)], type: DocumentType::Proforma));
        self::assertSame(['offer'], $this->seriesOffered($this->page($b, '/invoices')));
        self::assertStringContainsString('Offer Buyer', $this->page($b, '/invoices?series_key[]=offer')->text());
        // An invoice and its rectifying invoice, in a series of its own.
        $this->issuer();
        $id = $drafts->createBlank(new DraftInput(customer: new CustomerSnapshot('Shop Buyer', new PostalAddress('ES', 'Calle 1', null, '28001', 'Madrid'), new TaxId('B12345674', 'ES')), seriesKey: 'shop', lines: [new DraftLineInput('A', 10_000, 100, 210_000)]));
        $this->service($this->c, InvoiceIssuerServiceInterface::class)->issue($id, $this->version($id));
        $rectification = $this->service($this->c, RectificationServiceInterface::class);
        $rectification->createDraft(new InvoiceId($id), new RectificationInput(RectificationKind::Differences, RectificationCause::R1, 'credit', [new DraftLineInput('Discount', 10_000, -10, 210_000)]));
        $page = $this->page($b, '/invoices');
        self::assertSame(['credit', 'offer', 'shop'], $this->seriesOffered($page));
        self::assertStringContainsString('Credit notes (credit)', $page->text());
        self::assertStringContainsString('Shop (shop)', $page->text());
        self::assertStringNotContainsString('Offer Buyer', $this->page($b, '/invoices?series_key[]=credit')->filter('[data-testid="invoice-list"]')->text());
        // The other callers of seriesInUse() still get the series of one type.
        self::assertSame(['shop'], array_map(static fn (SeriesUsage $usage): string => $usage->seriesKey, $this->service($this->c, InvoiceReaderInterface::class)->seriesInUse()));
        // Nothing of it for who may not see the invoices.
        $this->state($this->c)->grants['view'] = false;
        $b->request('GET', '/invoices');
        self::assertSame(404, $b->getResponse()->getStatusCode());
    }

    public function testSeriesFilter(): void
    {
        $b = $this->look('inside');
        // Without a series in use there is no field, and an old link to one shows its error, not the unfiltered list.
        $page = $this->page($b, '/invoices');
        self::assertCount(0, $page->filter('details[data-nowo-ui-filter-choices]'));
        self::assertStringContainsString('No invoices', $page->text());
        $page = $this->page($b, '/invoices?series_key[]=gone');
        self::assertStringContainsString('Some filters are not valid', $page->text());
        self::assertNotSame([], $this->errors($page, 'series_key', 'inside'));
        // With one: a one-line field that reads "Any series", the name ticked, or how many are.
        $this->draft();
        self::assertSame('Any series', $this->page($b, '/invoices')->filter('[data-nowo-ui-filter-choices-value]')->text());
        self::assertStringContainsString('(default)', $this->page($b, '/invoices?series_key[]=default')->filter('[data-nowo-ui-filter-choices-value]')->text());
    }

    public function testMoreSeriesThanTheFilterTakesShowsItsError(): void
    {
        $b = $this->look('inside');
        $this->issued();
        $em = $this->c->get('nowo_invoice_kit.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        $table      = $em->getClassMetadata(Invoice::class)->getTableName();
        $row        = $connection->fetchAssociative('SELECT * FROM ' . $table);
        self::assertIsArray($row);
        self::assertIsString($row['id']);
        $types = array_map(static fn (mixed $value): ParameterType => is_bool($value) ? ParameterType::BOOLEAN : ParameterType::STRING, $row);
        $keys  = ['default'];
        foreach (range(1, InvoiceFilter::MAX_SERIES) as $n) {
            $keys[] = 's' . $n;
            // Fixed ids that cannot meet the random id of the issued invoice (its last digits could be 001 to 050).
            $connection->insert($table, ['id' => sprintf('00000000-0000-4000-8000-%012d', $n), 'series_key' => 's' . $n, 'series_label' => 'Series ' . $n, 'number' => 'S' . $n, 'period_key' => 'p' . $n] + $row, $types);
        }
        $page = $this->page($b, '/invoices?' . http_build_query(['series_key' => $keys]));
        self::assertStringContainsString('At most 50 series.', implode(' ', $this->errors($page, 'series_key', 'inside')));
        self::assertStringNotContainsString('F2026-00001', $page->filter('[data-testid="invoice-list"]')->text());
        self::assertSame([], array_diff($keys, $this->seriesOffered($page)));
    }

    public function testAnUnreadableValueStillNeedsThePermission(): void
    {
        $b                                     = $this->look('inside');
        $this->state($this->c)->grants['view'] = false;
        $b->request('GET', '/invoices?from=bad');
        self::assertSame(404, $b->getResponse()->getStatusCode());
    }

    private function look(string $names): KernelBrowser
    {
        return $this->ui([], $this->host($names));
    }

    /**
     * A host in the 7 languages (`Accept-Language`) with the names of its list filters above or inside the fields.
     *
     * @return Closure(ContainerConfigurator, string): void
     */
    private function host(string $names): Closure
    {
        return static function (ContainerConfigurator $container, string $url) use ($names): void {
            (Host::standard())($container, $url);
            $container->extension('framework', ['default_locale' => 'en', 'enabled_locales' => FilterBarNames::LOCALES, 'set_locale_from_accept_language' => true]);
            $container->extension('nowo_ui_kit', ['theme' => ['pages' => ['list' => ['filters' => ['names' => $names]]]]]);
        };
    }

    private function html(KernelBrowser $b, string $url, string $locale): string
    {
        $b->request('GET', $url, server: ['HTTP_ACCEPT_LANGUAGE' => $locale]);
        $html = (string) $b->getResponse()->getContent();
        self::assertSame(200, $b->getResponse()->getStatusCode(), substr($html, 0, 4000));

        return $html;
    }

    private function page(KernelBrowser $b, string $url, string $locale = 'en'): Crawler
    {
        return new Crawler($this->html($b, $url, $locale), 'http://localhost' . $url);
    }

    private function more(Crawler $page): Crawler
    {
        return $page->filter('details[data-nowo-ui-filters-more]');
    }

    /**
     * @return list<string>
     */
    private function seriesOffered(Crawler $page): array
    {
        return $page->filter('input[name="series_key[]"]')->each(static fn (Crawler $i): string => (string) $i->attr('value'));
    }

    /**
     * The error texts of a field.
     *
     * @return list<string>
     */
    private function errors(Crawler $page, string $field, string $look): array
    {
        $errors = $look === 'inside' ? $page->filter('#' . $field . '_errors li') : $page->filter('#' . $field)->closest('.nowo-ui-filters__field, .nowo-ui-form-row')?->filter('li');

        return $errors instanceof Crawler ? $errors->each(static fn (Crawler $li): string => $li->text()) : [];
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<mixed>
     */
    private function sorted(array $values): array
    {
        $out = [];
        foreach ([...self::VISIBLE, ...self::FOLDED, 'per_page'] as $name) {
            $out[$name] = $values[$name] ?? null;
        }

        return $out;
    }
}
