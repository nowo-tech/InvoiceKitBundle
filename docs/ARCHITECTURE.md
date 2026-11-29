# Architecture

InvoiceKit follows the house layering (REQ-ARCH-001), checked by Deptrac (`deptrac.yaml`, REQ-ARCH-002):

| Layer | Namespace | May use |
|---|---|---|
| Domain | `Domain\*` (values, enums, model, tax engine, numbering, ports, read models, events, exceptions) | PSR only |
| Application | `Application\*`, `Api\*` | Domain, PSR, transaction contract |
| Infrastructure | `Infrastructure\*` (Doctrine, crypto, Symfony adapters) | Domain, Application, Symfony, Doctrine, Twig, transaction-doctrine, UiKit / FormKit |
| UI | `Infrastructure\Symfony\{Controller,Form,Routing,Command,Http,Api}` | the same, plus Infrastructure |
| Bridge | `Bridge\*` (ReportKit, DoctrineEncrypt) | the optional packages |
| DependencyInjection | the bundle class, `Infrastructure\Symfony\DependencyInjection\*` | everything (composition root) |

Entities are plain PHP classes with XML mapping on the kit's private entity manager (or the default one); hosts refer to
invoices by id and the kit refers to host records by opaque typed references. Ports (`Domain\Port`) are how the host
plugs its tenants, people, permissions, series, customers, sources, rates, brand, renderer, mail and audit in; every
port has a safe default.

The issue is two write units with the render between them ([CONTRACT.md §9](CONTRACT.md#9-numbering-and-the-issue));
see [CONCURRENCY.md](CONCURRENCY.md) for the write paths and conflicts.
