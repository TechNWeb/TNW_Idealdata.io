# CLAUDE.md — TNW_Idealdata (Magento 2 module)

Merchant-facing **Adobe Commerce / Magento 2** module for the IdealData platform
(`TechNWeb/tnw_idealdata.io`). Namespace `TNW\Idealdata\` (PSR-4), composer package
`tnw/module-idealdata`. It is the on-store companion to the `idealdata3-adobecommerce`
connector: it exposes authenticated REST endpoints the connector calls, and hosts the
**storefront pixel** (customer-data identity section + loader injection + config).

## Layout / conventions

- **REST endpoints:** `etc/webapi.xml` route → `Api/*Interface.php` (`@api`, typed
  params — WebAPI marshals the JSON body by matching top-level keys to parameter
  names) → `Model/*.php` implementation, wired by a `<preference>` in `etc/di.xml`.
  Return DTOs are an `Api/Data/*Interface` + `Model/Data/*` (extends `DataObject`) pair
  with a matching `di.xml` preference (see the FailedTransaction + PixelConfig pairs).
- **ACL:** module resources under `Magento_Backend::admin` in `etc/acl.xml`
  (`TNW_Idealdata::config`, `TNW_Idealdata::failed_transactions_read`). Each webapi
  route references a resource in `<resources>`; a route MAY reuse a **core** resource
  (e.g. `/V1/order/status` → `Magento_Sales::sales`, pixel-config → `Magento_Catalog::products`).
- **Admin config:** `etc/adminhtml/system.xml` (+ defaults in `etc/config.xml`), tab
  `idealdata_tab`. Config paths are `<section>/<group>/<field>`.
- **Tests:** plain PHPUnit `TestCase` under `Test/Unit/`, mocking Magento deps with
  `getMockBuilder(...)->disableOriginalConstructor()`. No module-local `phpunit.xml`
  (relies on the host Magento's config).
- **Versioning:** bump BOTH `etc/module.xml` `setup_version` and `composer.json`
  `version` together on a shippable change (and the README install line). Current: **1.17.0**.
  **3-part semver since 1.17.0** (was 2-part: `1.16`); tags are `vX.Y.Z` and Packagist
  publishes from the tag. Releasing = tag + push; the Packagist webhook does the rest.
  ⚠️ `composer validate` warns that `version` is redundant for a Packagist package —
  **keep it anyway**, the Adobe Commerce Marketplace requires it. Do not "fix" that warning.
- **Marketplace:** this module is also published to the Adobe Commerce Marketplace,
  wrapped in a `tnw/idealdata` **metapackage** whose manifest and build tooling live in
  `../idealdata3-adobecommerce/plugin/` + `scripts/build-metapackage-zip.sh` (NOT here).
  The metapackage pins this module's version **exactly**, so a release here must be
  tagged and live on Packagist *before* the metapackage is built — the build script
  refuses otherwise. Full contract:
  `../idealdata3-docs/_docs/adobe-commerce-marketplace-submission.md`.
- **Lint:** `phpcs.xml.dist` configures the `Magento2` coding standard Adobe runs during
  Marketplace technical review. The standard is deliberately NOT a `require-dev` (that
  would ship dev tooling in the manifest merchants install) — install it globally, see
  the file header. Run `phpcs` before any Marketplace submission.
- Validate edits locally with `php -l` (all PHP) + a `DOMDocument` load per XML file.
  Storefront JS: `node --check` + the module's own dependency-free suite,
  `node Test/Js/cart-tracking.test.js` (Node `vm`; do NOT add a JS build chain).
- `FEATURES.md` is a stale snapshot of v1.3 and documents none of the pixel work —
  the pixel's live documentation is `README.md`.

## Optional Adobe Commerce B2B — what is compile-safe and what is not

The B2B extension (`Magento_Company` et al.) is a **separate paid Adobe product** that most
merchants installing this module do not have. Reading company data therefore has to be
written so that a store WITHOUT it compiles and runs unchanged.

⚠️ **`setup:di:compile` will NOT catch the dangerous mistake.** That is the load-bearing
fact, and it is the opposite of what a careful reader assumes. Measured on PHP 8.4 and read
out of the 2.4-develop compiler source:

| how the optional class is referenced | `setup:di:compile` (B2B absent) | runtime (B2B absent) |
|---|---|---|
| `\Magento\Company\…::class` (inline **or** via `use`) | passes | **safe** — resolved at parse time to a plain string, no autoload |
| `class_exists()` / `interface_exists()` | passes | **safe** — `false` (one wasted autoload attempt) |
| `$obj instanceof \Magento\Company\…` | passes | **safe** — `false`, no autoload |
| `catch (\Magento\Company\…Exception $e)` that does not match | passes | **safe** — falls through, no autoload |
| `method_exists($obj, 'getCompanyAttributes')` | passes | **safe** — `false` |
| **constructor / property / return TYPE HINT** | **passes — silently** | 🚨 **FATAL** `Error: Class … not found` |
| `di.xml` `<preference>` / `<argument>` naming it | **FAILS** (`Preference declared for … but the latter does not exist`) | n/a |
| `…Factory` / `…\Proxy` hint on it | **FAILS** (`Invalid factory for nonexistent class`) | n/a |
| `extension_attributes.xml` typed to a B2B interface | **FAILS** (missing extension interface) | n/a |
| `implements` / `extends` it | fails at class load | fatal on load |
| any class constant that is not `::class` | passes | fatal when the line executes |

Why the type hint slips through: the compiler's area-config step iterates only classes it
found on disk (`Di\Compiler\Config\Reader::getConfigForScope`), and `Di\Code\Reader\Type::
isConcrete()` **swallows the `ReflectionException`** for a type it cannot load. So our
constructor argument is written into the compiled DI config as an unresolved
`_i_ => 'Magento\Company\…'`, and `ObjectManager\Factory\Compiled::create()` reaches
`new $type()` on it the first time the owning class is instantiated. On a plugin attached to
`CustomerRepositoryInterface` that is **every request that touches a customer** — a green
build that takes the merchant's store down. XML and generated-entity mistakes are the *safe*
kind: they fail loudly at compile with a message naming the class.

**So the rule is a code-style rule, not something the toolchain enforces for you:** a B2B
FQCN may appear only as a `::class` constant or inside a quoted string — never in a type
position, never in any XML. `Plugin/CustomerRepositoryPlugin.php` is the working precedent
(`ModuleManager::isEnabled('Magento_Company')` gate + `ObjectManagerInterface->get(…::class)`),
and it has shipped on non-B2B stores since 1.x.

⚠️ **Never ask B2B for a fact B2B already puts on the payload.** `Magento_Company` declares
its own `company_attributes` extension attribute on `CustomerInterface`, so
`/V1/customers/search` already returns `extension_attributes.company_attributes.company_id`
on a B2B store and nothing at all on a non-B2B one — which is exactly what the connector
reads to set `isB2B` and resolve the company link. Extending this module is worth it only
for what the REST API genuinely cannot answer: `GET /V1/company` returns **no `created_at`
and no `updated_at`** (Adobe's published `CompanyInterface` reference — `rejected_at` is the
only timestamp), so companies cannot be synced incrementally through it; and it names only
`super_user_id`, so a company payload cannot state its own membership.

⚠️ **`extension_attributes.customer_type`, written by `CustomerRepositoryPlugin`, has no
consumer left.** It predates the unified-companies work, which replaced it with `isB2B`
derived from `company_attributes.company_id`; a repo-wide search of
`idealdata3-adobecommerce` finds **zero** references to `customer_type`, and the only
mention anywhere is the stale `FEATURES.md`. It is not free: the plugin calls
`CompanyManagementInterface::getByCustomerId()` per customer and
`AddressRepositoryInterface::getById()` per customer that has a default billing address, so
a 100-customer page of the connector's incremental sync pays up to ~200 extra queries to
compute a field nobody reads. Retiring it is a breaking change for any merchant reading the
attribute directly, so it needs a decision rather than a delete — but do not build on it.

## Storefront pixel

Reports logged-in-customer presence + activity to IdealData. Two on-store pieces:

1. **Identity** — `CustomerData/Identity.php` (`SectionSourceInterface`) exposes the
   numeric `customer_id` via the `tnw-idealdata-identity` customer-data section
   (loads post-FPC via `/customer/section/load`, so it is depersonalization-safe —
   inline-PHP `setCustomerId` is rejected under Full Page Cache). Persisted at
   `localStorage['mage-cache-storage']['tnw-idealdata-identity'].customer_id` — the
   cross-repo key the `idealdata3-pixel` SDK adapter reads.
2. **Loader** — `Block/Pixel/Loader.php` + `view/frontend/templates/pixel/loader.phtml`
   inject the async loader (`before.body.end`), gated by config.
3. **Cart tracking** (since 1.15) — `view/frontend/web/js/cart-tracking.js`, injected by
   the same template/gate as a classic script configured via data-attributes. Reports
   `cart.add`/`cart.remove` by DIFFING the core `cart` customer-data section, because
   **Hyvä dispatches no add-to-cart JS event** (and ships no jQuery/RequireJS) for the
   SDK's native-event layer to hook — it hooks `private-content-loaded` plus a
   `mage-cache-storage` watch, with the baseline persisted in `localStorage` so
   non-AJAX form posts are caught on the next page load. Theme-agnostic on purpose:
   it runs on Luma too. **Ownership split (do not "simplify"):** the SDK's de-dup is
   ONE-DIRECTIONAL (an explicit `track()` suppresses only the auto-capture diff that
   FOLLOWS it) and `cartAutoCapture` comes per-store from ingest, so the bridge
   reports ONLY while `window.idealdataPixelCore` (the SDK core global) is absent —
   the SDK can only report changes it sees after its core seeds its baseline, so the
   two can never both report one action. The suppression rules (login/logout,
   order-success, stale baseline, absent section, multi-tab) are the other
   safety-critical part — see the file header and README.
   Root cause of the Hyvä gap lives in `idealdata3-pixel`: the collector's baseline
   is in-memory per page load, so an add that NAVIGATES is lost. Persisting it there
   would fix Hyvä store-wide without a module release — worth doing, and it must be
   coordinated with this bridge's ownership rule if it happens.

### Config is app-provisioned (do not ask the merchant to type it)

Config lives at `tnw_idealdata_pixel/general/{enabled,ingest_base_url,loader_url,token}`.
The IdealData app **pushes** these values in via `PUT /rest/V1/tnw-idealdata/pixel-config`
(`Api/PixelConfigManagementInterface` → `Model/PixelConfigManagement`: writes the paths
via `WriterInterface` + flushes config + full_page caches). The `system.xml` fields are
**read-only / IdealData-managed** (`Block\Adminhtml\System\Config\ReadOnlyField`);
`bin/magento config:set` is the fallback for stores not using app provisioning. Full
cross-repo contract: `../idealdata3-docs/_docs/pixel/adobe-commerce-config-provisioning.md`.

**Read-back + heal (since 1.7).** `GET /rest/V1/tnw-idealdata/pixel-config`
(`PixelConfigManagementInterface::get` → `PixelConfigStateInterface`) returns the
LIVE config so the app reconciles its stored mirror + heals drift — AC is the
source of truth for what's actually running. The **raw token is never returned**:
only `token_present` + a `token_sha256` fingerprint (hash-compared against the
app's stored active-token SHA-256). Same ACL as the write. `save` also gained a
**token-preserve** path: `enabled:true` + an EMPTY `token` keeps the stored token
(so the app can re-push corrected enabled/URLs to heal drift WITHOUT minting a
raw token — it stores only a hash).

> **⚠️ Pixel-config endpoint ACL — intentional shortcut + follow-up TODO.**
> `PUT /rest/V1/tnw-idealdata/pixel-config` is guarded by the core
> `Magento_Catalog::products` resource, **not** a dedicated one. Reason: the IdealData
> integration already holds `Magento_Catalog::products` (product sync + Signal 30), so
> reusing it needs **no new grant and no integration reauthorization** for existing
> merchants. The trade-off is a slightly broader-than-ideal ACL (pixel config gated by a
> product permission).
>
> **TODO (opportunistic, low priority):** introduce a dedicated
> `TNW_Idealdata::pixel_config_write` ACL resource and point the route at it — but only
> when a future module change ALREADY forces the integration to be reauthorized (i.e. a
> new grant becomes unavoidable for another reason). Piggy-back the pixel grant on that
> same reauthorization so we get the clean, tightly-scoped ACL for free. Do **not** add
> it as a standalone change — a lone new grant would force every existing merchant to
> reauthorize just for this.

## Docs repo sync — standing rule

After ANY change here, check the documentation hub (`../idealdata3-docs`) and
add/update/remove the relevant `_docs/` entry (pixel docs live in
`_docs/pixel/`; `pixel-decisions.md` is authoritative, `pixel-implementation.md` is the
append-only build log). Commit docs on the same branch name as the code change.
