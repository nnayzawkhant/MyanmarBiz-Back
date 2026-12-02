# MyanmarBiz Backend API

Backend-only Laravel REST API for MyanmarBiz. No frontend, Blade UI, or mobile
application is included.

## Foundation

- Laravel 13, PHP 8.3+, MySQL (`utf8mb4`, strict mode), and Laravel Sanctum
  personal access tokens.
- Versioned routes are mounted at `/api/v1`. The route files organize the API
  by domain; implemented endpoint groups are documented below.
- JSON success and error envelopes are centralized in
  `app/Http/Responses/ApiResponse.php`. API validation errors use HTTP 422,
  authentication errors 401, authorization errors 403, not-found errors 404,
  and server errors return a generic message without internal exception data.
- The default application timezone is `Asia/Yangon`. Store timestamps in UTC
  where required by a domain model and convert for shop-specific presentation
  when tenant settings exist.
- CORS allows only configured origins, does not allow credentials, and is
  limited to API and Sanctum CSRF paths.
- Local filesystem storage uses Laravel's private local disk by default.
  Database-backed queue and cache connections are configured. Queue jobs are
  dispatched after transaction commit.

## Platform Owner account seeding

`DatabaseSeeder` installs the baseline access-control roles and permissions,
then creates the Platform Owner only when all three credentials below are
configured. Outside local development, it does not create demo shops or
transactional business data.

To create the initial Platform Owner, set `PLATFORM_OWNER_NAME`,
`PLATFORM_OWNER_EMAIL`, and `PLATFORM_OWNER_PASSWORD` in the deployment
environment, then run `php artisan db:seed`. The password must be at least 12
characters and contain letters, mixed case, and numbers. The seeder does not
create an account when all three settings are empty, and rejects partial
configuration.

The seeder creates an active account with only the global `platform-owner`
role. Re-running it for that account is safe and does not reset its name or
password. It refuses to elevate an existing account that already has other
roles or business data. Keep these credentials out of source control and use
the application's authorized account-recovery process for later password
changes.

When `APP_ENV=local`, `DatabaseSeeder` also seeds five demo shops, their
domains, owners, catalogs, and these demo accounts:
`demo-platform-owner@local.myanmarbiz.test`,
`demo-owner@local.myanmarbiz.test`,
`demo-manager@local.myanmarbiz.test`,
`demo-cashier@local.myanmarbiz.test`,
`demo-staff@local.myanmarbiz.test`,
`demo-customer@local.myanmarbiz.test`, and
`demo-customer-2@local.myanmarbiz.test`,
`demo-owner-fashion@local.myanmarbiz.test`,
`demo-owner-grocery@local.myanmarbiz.test`,
`demo-owner-beauty@local.myanmarbiz.test`, and
`demo-owner-tech@local.myanmarbiz.test`. Each uses the password `password`.
These demo credentials are restricted to local development; do not expose
them in a publicly accessible environment.

The local demo seed also adds a larger, repeatable dataset for product,
inventory, CRM, online-order, POS, expense, review, wishlist, cart, and bundle
screens. It creates 1,200 additional products, 250 customers, 300 online
orders, 300 POS sales, and 120 expenses, with their related records. Run
`php artisan db:seed` with `APP_ENV=local` to create or refresh the complete
demo dataset. The main shop's large dataset is joined by four smaller sample
shops, each with its own catalog, opening inventory, and `*.localhost` domain.
The local multi-shop seeder refuses to run in other environments.

Open the storefront using the matching host and Vite port:
`http://demo-shop.localhost:5173`,
`http://fashion-shop.localhost:5173`,
`http://grocery-shop.localhost:5173`,
`http://beauty-shop.localhost:5173`, or
`http://tech-shop.localhost:5173`. The four additional shop owners are
`demo-owner-fashion@local.myanmarbiz.test`,
`demo-owner-grocery@local.myanmarbiz.test`,
`demo-owner-beauty@local.myanmarbiz.test`, and
`demo-owner-tech@local.myanmarbiz.test`; each uses `password`.

## API endpoints

| Method | Endpoint | Purpose |
| --- | --- | --- |
| GET | `/api/v1/health` | API liveness |
| GET | `/api/v1/version` | Application and API version |
| POST | `/api/v1/files` | Authenticated upload |
| GET | `/api/v1/files/{file}` | Public URL redirect or authorized private stream |
| GET | `/api/v1/files/{file}/thumbnail` | Public thumbnail redirect or authorized private stream |
| DELETE | `/api/v1/files/{file}` | Authorized soft-delete and storage cleanup |

`/up` remains Laravel's framework health route. The versioned `health` route
is a liveness check only; it does not claim that MySQL, queues, or external
services are available.

## OpenAPI / Swagger

The complete OpenAPI 3.0 specification is in [`docs/openapi.yaml`](docs/openapi.yaml).
Load that file into Swagger UI or another OpenAPI-compatible viewer to explore
the API, schemas, authentication requirements, and request/response examples.
No Swagger UI frontend or application route is included.

## SaaS subscriptions

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/platform/plans` | Platform Owner with `platform.plans.manage` | List plans, prices, and database-defined features |
| POST | `/api/v1/platform/plans` | Platform Owner with `platform.plans.manage` | Create a plan and its feature values |
| PUT | `/api/v1/platform/plans/{plan}` | Platform Owner with `platform.plans.manage` | Update a plan and replace its feature set |
| DELETE | `/api/v1/platform/plans/{plan}` | Platform Owner with `platform.plans.manage` | Soft-delete a plan without active subscriptions |
| GET | `/api/v1/platform/subscriptions` | Platform Owner with `platform.subscriptions.manage` | Paginated subscription oversight |
| GET | `/api/v1/platform/subscription-payments` | Platform Owner with `platform.subscriptions.manage` | Paginated payment review; optionally filter by status |
| POST | `/api/v1/platform/subscription-payments/{payment}/verify` | Platform Owner with `platform.subscriptions.manage` | Verify a pending payment and activate its subscription |
| POST | `/api/v1/platform/subscription-payments/{payment}/revert-verification` | Platform Owner with `platform.subscriptions.manage` | Cancel a mistakenly verified payment and its subscription; requires an admin reason and lets the shop submit a new plan request |
| POST | `/api/v1/platform/subscription-payments/{payment}/fail` | Platform Owner with `platform.subscriptions.manage` | Mark a pending payment failed |
| POST | `/api/v1/platform/subscriptions/{subscription}/suspend` | Platform Owner with `platform.subscriptions.manage` | Suspend a current subscription |
| POST | `/api/v1/platform/subscriptions/{subscription}/activate` | Platform Owner with `platform.subscriptions.manage` | Reactivate a suspended subscription after payment |
| GET | `/api/v1/shop/subscription` | Shop Owner with `shop.subscriptions.view` | Read current plan, status, features, and recent payments |
| GET | `/api/v1/shop/subscription/plans` | Shop Owner with `shop.subscriptions.view` | List available plans |
| POST | `/api/v1/shop/subscription/subscribe` | Shop Owner with `shop.subscriptions.view` | Start a free plan, trial, or paid subscription |
| POST | `/api/v1/shop/subscription/cancel` | Shop Owner with `shop.subscriptions.view` | Cancel the current subscription |

Shops without a subscription are provisioned on the database-seeded Free plan.
Set `PLATFORM_KBZPAY_ACCOUNT_NAME` and `PLATFORM_KBZPAY_ACCOUNT_NUMBER` in the
backend environment to show the platform's KBZPay transfer details in the Shop
Owner billing page. Paid plan requests require a transaction reference and
create a pending payment; a client cannot set payment or subscription status.
Paid access is activated only after the Platform Owner verifies the reference
and payment. Cancelling a subscription also cancels its pending payment.
Trials use each plan's `trial_days`; unpaid trials become `past_due` when they
end, and expired subscriptions fall back to Free. Platform suspension is
enforced by subscription middleware.

## Platform Owner administration

All `/api/v1/platform/*` endpoints require an authenticated user with the
global `platform-owner` role. Shop Owners and other shop-scoped roles are
rejected before platform controllers run. Platform access does not imply
customer or shop membership; a Platform Owner cannot use customer permissions
or shop-scoped permissions.

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/api/v1/platform/dashboard` | Platform-wide shop, user, product, order, revenue, subscription, and domain statistics |
| GET | `/api/v1/platform/shops` | Paginated platform shop list |
| GET | `/api/v1/platform/shops/{shop}` | View a shop |
| POST | `/api/v1/platform/shops` | Create a shop |
| PUT | `/api/v1/platform/shops/{shop}` | Update a shop |
| POST | `/api/v1/platform/shops/{shop}/activate` | Activate a shop |
| POST | `/api/v1/platform/shops/{shop}/suspend` | Suspend a shop |
| GET | `/api/v1/platform/users` | Search and paginate users |
| GET | `/api/v1/platform/users/{user}` | View a user and their role assignments |
| PUT | `/api/v1/platform/users/{user}/status` | Change a user's account status |
| POST | `/api/v1/platform/users/{user}/roles` | Assign a global or shop-scoped role |
| GET | `/api/v1/platform/roles` | List roles and assigned permissions |
| POST/PUT/DELETE | `/api/v1/platform/roles` | Manage roles |
| GET | `/api/v1/platform/permissions` | List platform permissions |
| POST/PUT/DELETE | `/api/v1/platform/permissions` | Manage the permission catalog |
| GET/PUT | `/api/v1/platform/settings` | Read or update typed system settings |
| GET | `/api/v1/platform/reports/overview` | Date-filtered platform-wide metrics |
| GET | `/api/v1/platform/domains` | List domains for platform review |
| POST | `/api/v1/platform/domains/{shopDomain}/approve` | Approve a verified domain |
| POST | `/api/v1/platform/domains/{shopDomain}/reject` | Reject a domain |
| POST | `/api/v1/platform/domains/{shopDomain}/activate` | Reactivate a suspended domain |
| GET | `/api/v1/platform/audit-logs` | View paginated platform audit logs |

Role and permission administration is restricted by `platform.roles.manage`;
platform permissions cannot be attached to non-platform roles, and the
reserved Platform Owner role cannot be edited or deleted. See the audit-log
section for shop and platform log access requirements.

Feature values are stored as JSON in `subscription_plan_features`. Keys are
database-defined rather than inferred from plan names; boolean capabilities are
read as booleans, numeric limits use `-1` to mean unlimited, and missing
features or limits do not grant access. Subscription middleware gates POS,
CRM, reports, advanced reports, custom domains, product creation, order
creation, and file storage using the current shop's stored subscription values.
`storage_limit` is measured in bytes.

## Notifications

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/api/v1/notifications` | List the authenticated user's notifications; supports `per_page` (1–100) |
| POST | `/api/v1/notifications/{notification}/read` | Mark one owned notification as read |
| POST | `/api/v1/notifications/read-all` | Mark all of the authenticated user's unread notifications as read |

Business events are persisted as database notifications immediately. Email
delivery uses the `notifications` queue and is dispatched after the surrounding
database transaction commits. Notification APIs are scoped to the authenticated
user; another user's notification ID is not accessible.
Run a queue worker for email delivery and Laravel's scheduler at 08:00 daily for
subscription lifecycle reminders.

## Audit logs

| Method | Endpoint | Access |
|---|---|---|
| GET | `/api/v1/shop/audit-logs` | Active shop member with `shop.audit-logs.view`; results are scoped to the current shop |
| GET | `/api/v1/platform/audit-logs` | Platform Owner with `platform.audit-logs.view` |

Audit records capture actor, shop, action/module, entity, before/after values,
request IP/user agent, and creation timestamp. Results are paginated and can
be filtered by `module`, `action`, `user_id`, `from`, and `to`. Audit entries
are append-only through the application; there are no update/delete APIs.

## Project layout

```text
app/
  Actions/ Enums/ Events/ Exceptions/ Jobs/ Notifications/ Policies/
  Http/Controllers/Api/V1/
  Http/Middleware/ Requests/ Resources/ Responses/
  Models/
  Services/{Tenant,Domain,File,Image,PDF,Inventory,Order,Payment,POS,Report,Subscription}/
  Support/
routes/api/v1.php
routes/api/v1/{auth,platform,shop,storefront,product,category,inventory,
  customer,cart,checkout,order,payment,pos,discount,expense,report,
  subscription,domain,file,notification}.php
```

Services, actions, and domain route files are extension points, not stub
business implementations. No repository layer is introduced: use Eloquent
query scopes and focused query services where they provide a real benefit.

## Response, request, resource, and query conventions

- Use `ApiResponse::success()` or the base controller's `respond()` for
  non-resource results.
- Use `ApiResponse::resource()` / `respondWithResource()` for a
  `BaseApiResource`; resources should explicitly expose safe fields rather than
  serializing models directly.
- Use `ApiResponse::paginated()` / `respondWithPagination()` for
  `LengthAwarePaginator`; provide an explicit transformer so paginated models
  are not serialized without an intentional field selection. Metadata includes
  current page, page size, total, last page, and result range.
- Extend `BaseApiRequest` for validation. Its authorization default denies
  access; explicitly authorize each request. `ApiListRequest` defines standard
  `page`, `per_page` (1–100, default 20), `search`, and `sort` query validation.
- `ApiQuery` applies search/filter/sort only to caller-provided column
  allow-lists. Never pass client-provided column names to SQL ordering.
- Keep controllers limited to HTTP orchestration. Put business rules in
  actions/services and use database transactions for multi-write operations.

## Local setup

1. Create a MySQL database named `myanmarbiz` with `utf8mb4`.
2. Copy `.env.example` to `.env`. Configure `DB_HOST`, `DB_PORT`,
   `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`; set `APP_DEBUG=false` in
   production and replace the example CORS origins with the exact trusted
   client origins.
3. Install dependencies and generate an application key:

   ```sh
   composer install
   php artisan key:generate
   ```

4. Run the initial framework/Sanctum migrations:

   ```sh
   php artisan migrate
   ```

5. Seed the default roles and permissions, then start the API and run tests:

   ```sh
   php artisan db:seed
   php artisan serve
   php artisan test
   ```

The local `.env` is machine-specific and must never be committed or shared.
Use `.env.example` as the safe configuration template.

## Configuration

- **MySQL:** `.env.example` defaults to MySQL; tests use in-memory SQLite.
- **Sanctum:** installed and configured in `config/sanctum.php`, including a
  seven-day configurable token expiry. Authentication uses personal access
  tokens and requires HTTPS in production.
- **CORS:** configure comma-separated exact origins via
  `CORS_ALLOWED_ORIGINS`; wildcard origins and credentialed CORS are disabled.
- **Timezone:** `APP_TIMEZONE=Asia/Yangon`.
- **Storage:** `FILESYSTEM_DISK=local` stores files on the private local disk.
- **Logging:** daily log rotation with configurable retention and level.
- **Queue/cache:** database drivers are ready; queue dispatch defaults to
  after-commit behavior.

## Authentication API

All routes are prefixed with `/api/v1`. Registration requires the default
Customer role, so run `php artisan db:seed` before accepting registrations.
Login accepts a single `login` field containing either an email address or
phone number; `device_name` is optional and labels the issued token.

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| POST | `/api/v1/auth/register` | Public, 5/minute | Create an active customer account and issue a token |
| POST | `/api/v1/auth/login` | Public, 6/minute | Authenticate with email or phone and issue a token |
| POST | `/api/v1/auth/logout` | Bearer token | Revoke the current token |
| POST | `/api/v1/auth/refresh` | Bearer token | Rotate the current token; the presented token is revoked |
| GET | `/api/v1/auth/me` | Bearer token | Return the authenticated user's safe profile |
| PUT | `/api/v1/auth/profile` | Bearer token | Update name, email, and/or phone |
| PUT | `/api/v1/auth/password` | Bearer token, 5/minute | Change password and revoke other tokens |

Send protected requests with `Authorization: Bearer <token>` and
`Accept: application/json`. Login accepts:

```json
{
  "login": "owner@example.com",
  "password": "YourStrongPassword123",
  "device_name": "web"
}
```

Registration requires `name`, `email`, `password`, and
`password_confirmation`; `phone` is optional. Profile updates accept any
non-empty subset of `name`, `email`, and `phone`. Password changes require
`current_password`, `password`, and `password_confirmation`. Passwords must be
at least 12 characters with letters, mixed case, and numbers. Successful
registration/login returns HTTP 201/200 respectively and the common response
envelope with `data.user` and `data.token`. User resources explicitly allow-list
public profile fields. Validation errors return HTTP 422; invalid credentials
or missing/invalid bearer tokens return HTTP 401.

The refresh endpoint is Sanctum personal-token rotation, not an OAuth refresh
grant. Call it with a currently valid bearer token and replace that token with
the returned one. Password changes retain the token used for the request and
revoke the user's other personal access tokens. Updating an email or phone
clears its corresponding verification timestamp.

## Current scope

This deliverable includes the API and database foundations, authentication,
database-driven RBAC, shop/domain APIs, centralized file management,
tenant-specific categories and products, product variants, inventory APIs,
shop-scoped customer CRM, storefront checkout, order management, and payment
proof review, and physical-store POS workflows.

## Database foundation

The initial schema migrations add:

- **Identity:** `users` gains a nullable unique phone, account status,
  phone-verification and last-login timestamps, and soft deletion. Email
  verification remains from the Laravel base schema.
- **RBAC:** `roles`, `permissions`, `role_permissions`, and `user_roles`.
  Permissions use structured slugs; role assignments include a nullable
  `shop_id` so one user can have distinct roles in separate shops.
- **Shops:** `shops`, `shop_members`, `shop_settings`, and `shop_domains`,
  including tenant-oriented composite indexes and uniqueness constraints.
- **File management:** `files` stores tenant-scoped upload metadata and provides
  the `shops.logo_file_id` foreign key. Private content remains on a private
  disk; only approved image categories may be public.
- **Inventory:** `inventories` holds current on-hand/reserved quantities per
  tenant product or variant; `inventory_transactions` records every stock and
  reservation change.
- **Customer CRM:** `customers` identifies an optional platform customer
  account; `shop_customers` stores the independent per-shop profile and
  purchase aggregates. Addresses, tags, and notes are scoped to that
  shop-customer relationship.
- **Platform operations:** `system_settings` and append-only `audit_logs` with
  JSON old/new value snapshots.

### Relationship summary

```text
users 1 ── * shops (owner_id)
users * ── * shops (shop_members)
users * ── * roles (user_roles, optionally scoped by shop_id)
roles * ── * permissions (role_permissions)
shops 1 ── * shop_members, user_roles, shop_settings, shop_domains, audit_logs
shops * ── 0..1 files (logo_file_id)
users 1 ── * files (uploaded_by), audit_logs
shops 1 ── * products 1 ── * product_variants
products / product_variants 1 ── 0..1 inventories 1 ── * inventory_transactions
users 1 ── * inventory_transactions (nullable actor)
users 1 ── 0..1 customers 1 ── * shop_customers
shops 1 ── * shop_customers 1 ── * customer_addresses, customer_tags, customer_notes
```

In MySQL, user-role uniqueness uses a functional unique index over
`COALESCE(shop_id, 0)`, which enforces one global assignment when `shop_id` is
null and one assignment per shop. SQLite tests use an equivalent stored
generated scope key. Shop, membership, domain, and setting values use PHP
backed enums in Eloquent models; monetary or decimal setting values stay strings
to avoid floating-point conversion.

### Seeder

`AccessControlSeeder` idempotently creates the Platform Owner, Shop Owner,
Shop Manager, Cashier, Staff, and Customer roles plus structured permissions.
It synchronizes each default role's permissions on each seed run. It does not
create a user or embed credentials.

```sh
php artisan migrate
php artisan db:seed
```

To check migration state:

```sh
php artisan migrate:status
```

## Database-driven RBAC

Roles and permission assignments are loaded from `roles`, `permissions`,
`role_permissions`, and `user_roles`. Run `php artisan db:seed` to create the
six default roles and permission catalog. Authorization reads the current
database assignments; role or permission names are not embedded in controllers.

Platform permissions (`platform.*`) and global storefront/customer permissions
(`storefront.*`, `customer.*`) are granted only through global role assignments
(`user_roles.shop_id IS NULL`). Tenant permissions require all of:

1. An active `shop_members` row for the authenticated user and shop.
2. A role assignment for that same `shop_id`.
3. The permission attached to that role in `role_permissions`.

The Shop Owner role additionally requires `shops.owner_id` to match the
authenticated user. Owners still need an active membership and a scoped role
assignment. Platform Owner permissions apply to platform operations; they do
not implicitly grant shop product, order, or POS permissions.

Use the model helper or Laravel Gate, always passing a resolved `Shop` model
for tenant operations:

```php
$user->hasPermission('shop.products.create', $shop);
$user->can('shop.products.create', $shop);
$user->can('update', $shop); // ShopPolicy
```

`permission:<slug>` and `shop.member` middleware require authentication and use
a route-bound `Shop` model (including a parent shop on nested routes). A raw
request `shop_id` is not used as authorization context:

```php
Route::middleware(['auth:sanctum', 'shop.member', 'permission:pos.create'])
    ->post('/shops/{shop}/pos/orders', ...);
```

Policies are registered for shops, with permission-backed policy examples for
products, orders, customers, and POS. Pass the route-bound shop to those Gate
abilities; for example, `$user->can('pos.refund', $shop)`. When domain models
are added, scope their queries to the authorized shop as well as applying the
policy to prevent cross-tenant record lookup.

### Adding permissions

1. Add a unique, namespaced slug to `AccessControlSeeder`'s permission catalog
   (for example `shop.products.archive`).
2. Add the permission slug to the intended role assignment list in that seeder.
   Avoid broad grants unless the role requires them.
3. If using a policy/Gate ability, add a policy method that delegates to
   `$user->hasPermission('<slug>', $shop)` and register the ability in
   `AppServiceProvider`.
4. Protect the route with `permission:<slug>` or `Gate::authorize`, and make
   sure it uses a route-bound shop model for tenant permissions.
5. Add tests for an allowed role, a denied role, and cross-shop access.

Re-run `php artisan db:seed`; the seeder is idempotent and synchronizes the
default role grants.

## Multi-tenant Shop API

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| POST | `/api/v1/platform/shops` | Platform Owner | Create a pending shop and assign its owner |
| GET | `/api/v1/platform/shops` | Platform Owner | Paginated/filterable shop list |
| GET | `/api/v1/platform/shops/{shop}` | Platform Owner | Read a shop |
| PUT | `/api/v1/platform/shops/{shop}` | Platform Owner | Update profile or set status |
| DELETE | `/api/v1/platform/shops/{shop}` | Platform Owner | Soft-delete a shop |
| GET | `/api/v1/shop` | Shop Owner | Read the resolved current shop |
| PUT | `/api/v1/shop` | Shop Owner | Update shop profile |
| GET | `/api/v1/shop/settings` | Shop Owner | Read current-shop settings |
| PUT | `/api/v1/shop/settings` | Shop Owner | Upsert typed settings |

Platform shop creation accepts an active `owner_id` and shop profile fields.
New shops start in `pending`; a Platform Owner can change status to `active`,
`suspended`, or `inactive` using the platform update endpoint. Shop Owners
cannot change shop status, identifiers, or ownership. `DELETE` soft-deletes the
shop. Platform lists accept `page`, `per_page`, `search`, `status`, and the
allow-listed `sort` values `created_at`, `-created_at`, `name`, `-name`,
`status`, and `-status`.

The current-shop API never accepts a `shop_id`. Tenant context is selected from
an active shop domain matching the request host; if no domain matches, exactly
one active shop membership is required. Multiple memberships without a domain
return HTTP 409. The resolved shop must have an active membership for the
authenticated user, and suspended/inactive shops are denied. Pending shops can
be configured by their owner. Configure trusted host handling at the ingress;
domain resolution is not an authorization substitute.

All tenant-owned query builders should be scoped through
`TenantQuery::forCurrentTenant($query)`. It requires the model table to contain
`shop_id` and gets its value from `TenantContext`; it does not read client input.
Tenant-owned records must also have a `shop_id` foreign key to `shops.id`.

Settings are submitted as typed entries, for example:

```json
{
  "settings": [
    { "key": "checkout.enabled", "type": "boolean", "value": true },
    { "key": "checkout.tax_rate", "type": "decimal", "value": "7.50" },
    { "key": "checkout.payment_options", "type": "json", "value": [
      { "code": "cash_on_delivery", "label": "Cash on delivery" }
    ] }
  ]
}
```

Decimal settings are stored as strings to avoid floating-point conversion.
Only platform role assignments with the corresponding database permission can
manage platform shops; tenant requests require membership, the owner-scoped
role, and the relevant database permission.

## Shop domain resolution

`GET /api/v1/domain/resolve` resolves the request host; callers do not send a
shop ID. Active records in `shop_domains` map subdomains such as
`fashion.myanmarbiz.com` and custom domains such as `www.fashionhouse.com` to
their shop. The platform root resolves as `platform`, `admin.myanmarbiz.com`
as `admin`, and localhost/`.test` hosts as `development`. Unknown, pending,
rejected, or suspended domains do not resolve. On localhost, and optionally on the configured platform domain,
authenticated single-shop membership fallback is configurable; multiple
memberships return HTTP 409. Admin hosts never use membership fallback.

Shop Owners can list and submit custom domains via `GET`/`POST
/api/v1/shop/domains`. Submission returns the DNS TXT record to publish at
`_myanmarbiz-verification.<domain>`. The TXT value is
`myanmarbiz-verification=<token>`; the token is returned once and stored as a
SHA-256 hash. Verify by posting that token to
`POST /api/v1/shop/domains/{shopDomain}/verify`. The server checks DNS and moves
the domain to `verified` only when the record matches. A missing record returns
HTTP 202 and `verification_required`; retry after DNS propagation.

Platform Owners with `platform.domains.manage` can review
`GET /api/v1/platform/domains`, approve verified domains, reject pending
requests, or suspend active domains. Approval activates the domain and makes it
primary when explicitly requested or when the shop has no primary domain.
Subdomains are provisioned by Platform Owners with
`POST /api/v1/platform/shops/{shop}/domains/subdomain`. The database enforces
global domain uniqueness and at most one primary domain per shop.

Configure `PLATFORM_DOMAIN` and `ADMIN_SUBDOMAIN` for deployment. Forwarded
host headers must only be trusted from controlled reverse proxies; the
application uses the validated request host as the domain key and never treats
a body/query `shop_id` as tenant identity.

## Product API

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/shop/products` | Shop member with `shop.products.view` | Tenant-scoped products with filters and pagination |
| POST | `/api/v1/shop/products` | Shop member with `shop.products.create` | Create product using server-persisted price values |
| GET | `/api/v1/shop/products/{product}` | Shop member with `shop.products.view` | Read a product |
| PUT | `/api/v1/shop/products/{product}` | Shop member with `shop.products.update` | Update product |
| DELETE | `/api/v1/shop/products/{product}` | Shop member with `shop.products.delete` | Soft-delete product |
| GET | `/api/v1/storefront/products` | Public, resolved active shop domain | List active products |
| GET | `/api/v1/storefront/products/{slug}` | Public, resolved active shop domain | Read active product by slug |

Shop product lists accept `page`, `per_page`, `search`, `category_id`,
`status` (`draft`, `active`, `archived`), `min_price`, `max_price`, `featured`,
and `sort` (`name`, `slug`, `sku`, `selling_price`, `created_at`; prefix `-`
for descending). Storefront lists support search, active category, price range,
featured, pagination, and sorting, and never return inactive products or
products under an inactive category. Prices are persisted as decimal columns;
any order/cart total must be calculated server-side from the stored product
price, not a client-provided calculated total.

Products and product images are constrained to the resolved tenant. Category
references must belong to that shop. Image IDs must refer to public
`product_image` records owned by the same shop; image data is stored in the
central `files` table and linked through `product_images`. Storefront resources
omit internal cost, SKU, barcode, inventory flags, and metadata.

### Product variants

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/shop/products/{product}/variants` | Shop member with `shop.products.view` | List a product's tenant-scoped variants |
| POST | `/api/v1/shop/products/{product}/variants` | Shop member with `shop.products.update` | Create a price/stock variant |
| PUT | `/api/v1/shop/products/{product}/variants/{variant}` | Shop member with `shop.products.update` | Update a variant |
| DELETE | `/api/v1/shop/products/{product}/variants/{variant}` | Shop member with `shop.products.update` | Soft-delete a variant |

Variant writes are nested under a product resolved in the current tenant;
variant IDs must also belong to that product. Each variant has a tenant-unique
SKU, database decimal prices, inventory/backorder settings, weight, JSON
attributes, and optional option values submitted as a name/value map, for example
`{"Size":"M","Color":"Black"}`. Option combinations must be unique for a
product. A variant's stored `price` is the authoritative price for that
selection; storefront product `selling_price`/`purchasable_price` is the lowest
currently purchasable variant price when variants exist, otherwise the product
price. Inactive and out-of-stock variants (unless backorders are enabled) are
not offered by the storefront. Stock is not submitted when creating or updating
a variant; use the inventory adjustment endpoint so all stock changes have a
transaction record. Products without variants use their own inventory row and
remain purchasable at the stored product price when in stock, untracked, or
configured to allow backorders.

### Storefront cart

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/storefront/cart` | Sanctum customer with `customer.cart.manage`, resolved active shop domain | Retrieve or initialize the current customer's cart |
| POST | `/api/v1/storefront/cart/items` | Same as above | Add quantity to a product/variant line |
| PUT | `/api/v1/storefront/cart/items/{item}` | Same as above | Set a line's quantity |
| DELETE | `/api/v1/storefront/cart/items/{item}` | Same as above | Remove a line |
| DELETE | `/api/v1/storefront/cart` | Same as above | Clear all cart lines |

Cart requests accept `product_id`, optional `variant_id`, and a positive
`quantity` with up to three decimal places. Repeated POSTs merge into the
existing matching product/variant line; PUT replaces its quantity. The shop
comes only from the active request host, while the customer comes from the
authenticated account. The first cart request creates that customer's global
and shop-specific customer profiles if needed.

Products and categories must be active and owned by the resolved shop. A
variant must be active and belong to the selected product. Tracked inventory is
checked against available stock (`quantity - reserved_quantity`); backorders
and products with inventory tracking disabled do not require stock. Cart edits
do not reserve inventory, so checkout rechecks and reserves stock. Unit prices
are taken from the persisted product or variant price, and line subtotals/cart
totals are computed by the API. Client price, subtotal, discount, and total
fields are rejected.

### Storefront checkout

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| POST | `/api/v1/storefront/checkout` | Sanctum customer with `customer.cart.manage`, resolved active shop domain | Validate cart, reserve tracked stock, and create a pending order |

Send an `Idempotency-Key` header and a JSON body containing
`customer_address_id`, `payment_method`, and optionally `discount_code` and
`customer_note`. The address must belong to this customer's profile in the
resolved shop. The endpoint rejects all client-supplied prices, totals,
discount amounts, shipping/tax amounts, and payment status.

Checkout revalidates each active product/variant and rejects stale cart prices
so the customer can review changed prices before retrying. It checks stock
under database locks and reserves tracked inventory using the shared inventory
transaction service. An order and its item snapshots are created only after
the validations pass, in the same transaction as the reservations; any failure
rolls all of those changes back. Orders start with `pending` order and payment
statuses. Selecting a payment option does not mark the order paid.

Shipping fee and tax rate are read from the shop's `checkout.shipping_fee`
(decimal) and `checkout.tax_rate` (percentage decimal) settings; both default
to zero. Tax is calculated on merchandise after discounts, excluding shipping.
Configured options use the JSON `checkout.payment_options` setting, for example
`[{"code":"cash_on_delivery","label":"Cash on delivery"}]`. Without this
setting, cash on delivery is the only offered option.

Discounts are managed by the owning Shop Owner at
`/api/v1/shop/discounts` (GET, POST, PUT, DELETE). Codes are normalized to
uppercase, and the API supports product, category, and shop-customer targeting.
The `discounts.manage` database permission is assigned to Shop Owners only.
Discount types are `fixed` or `percentage`, with decimal `value`, optional
minimum order amount, maximum discount, start/end times, global usage limit,
per-customer limit, and active/inactive status. Invalid, inactive, expired,
exhausted, or inapplicable codes are rejected by the same server-side
calculation service in checkout and POS. Checkout keys are stored as hashes,
scoped to shop and customer;
repeating the same key and payload returns the original order, while reusing it
with different checkout data returns HTTP 409.

### Order management

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/orders` | Authenticated customer with `customer.orders.view` | List only the caller's orders |
| GET | `/api/v1/orders/{order}` | Owning customer | Read an order and its status history |
| POST | `/api/v1/orders/{order}/cancel` | Owning customer with `customer.orders.cancel` | Cancel an eligible order |
| GET | `/api/v1/shop/orders` | Current shop member with `orders.view` | List tenant orders |
| GET | `/api/v1/shop/orders/{order}` | Current shop member with `orders.view` | Read a tenant order |
| PUT | `/api/v1/shop/orders/{order}/status` | Current shop member with `orders.update` | Advance an order through allowed statuses |
| GET | `/api/v1/platform/orders` | Platform Owner with `platform.orders.view` | Read-only cross-shop order oversight |
| GET | `/api/v1/platform/orders/{order}` | Platform Owner with `platform.orders.view` | Read a specific order |

Order lists accept `page`, `per_page`, `status`, `search` (order number), and
`sort` (`placed_at`, `created_at`, `order_number`, `status`, `total`, with a
leading `-` for descending). Only platform order lists accept `shop_id` as a
filter. Customer and shop order queries are derived from the authenticated
customer profile or resolved tenant, never from client-supplied tenant IDs.

The lifecycle is `pending -> confirmed -> processing -> ready_to_ship ->
shipping -> delivered -> completed`; eligible pre-shipment orders may instead
be cancelled, and delivered/completed orders may be returned before refund.
Every transition records its previous and new status, source, actor, note, and
timestamp. Cancelling an order releases its stock reservations through the
inventory service in the same transaction. Platform access is read-only.

Order and order-item pricing, contact, shipping-address, product-name, SKU,
variant, quantity, unit-price, discount, and subtotal values are snapshots.
Management endpoints do not recalculate history from current product records,
and application model guards prevent edits to snapshot fields.

### Payment management

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/payments` | Customer with `customer.orders.view` | List the caller's payments |
| GET | `/api/v1/payments/{payment}` | Owning customer | Read payment status and proof metadata |
| POST | `/api/v1/orders/{order}/payment-proof` | Owning customer with `customer.orders.create` | Upload a private proof and optional transaction reference |
| GET | `/api/v1/shop/payments/{payment}/proof` | Current shop member with `payments.view` | Stream the latest private proof |
| POST | `/api/v1/shop/payments/{payment}/verify` | Current shop member with `payments.verify` | Verify a submitted proof |
| POST | `/api/v1/shop/payments/{payment}/reject` | Current shop member with `payments.verify` | Reject a submitted proof with a reason |

Checkout creates one pending payment record from the server-calculated order
total and selected shop-configured payment option. Common option codes are
`cash_on_delivery` (or `cod`), `kbzpay`, `wavepay`, `aya_pay`, and
`bank_transfer`; shops can configure other codes and labels in
`checkout.payment_options`. Existing orders are migrated into the payments
table with their method, amount, currency, and supported status.

Proof uploads accept PDF, JPEG, PNG, or WebP files and are always stored as
private `payment_proof` files through `FileService`. Customer access is scoped
to their own orders/payments; shop access is derived from the resolved tenant
and database-backed permissions. Private proof downloads use
`GET /api/v1/files/{file}` and require authorization. Customers cannot submit
payment status or amount fields. Shop verification changes the status to
`verified`; rejection requires a reason. Both actions update the order's
payment status and create an audit log in the same transaction. Only an
authorized backend workflow may mark a payment `paid`; customer APIs expose no
such transition.

To add a permission for a new payment workflow, add its slug to
`AccessControlSeeder`, assign it to the appropriate database roles, and enforce
it in a policy. Do not rely on client-provided shop IDs or role-name checks.

### Point of sale

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| POST | `/api/v1/shop/pos/sessions/open` | Shop member with `pos.create` | Open a cashier session with opening cash |
| GET | `/api/v1/shop/pos/sessions/current` | Shop member with `pos.view` | Read the caller's open session |
| POST | `/api/v1/shop/pos/sessions/{session}/close` | Shop member with `pos.close` | Close a session and record actual cash |
| POST | `/api/v1/shop/pos/sales` | Shop member with `pos.create` and an open session | Record a sale and return its receipt snapshot |
| GET | `/api/v1/shop/pos/sales` | Shop member with `pos.view` | List tenant sales |
| GET | `/api/v1/shop/pos/sales/{sale}` | Shop member with `pos.view` | Read a sale and receipt details |
| POST | `/api/v1/shop/pos/sales/{sale}/refund` | Shop member with `pos.refund` | Refund a completed sale and return its stock |

Sale requests provide item `product_id`, optional `variant_id`, `quantity`,
`payment_method` (`cash`, `kbzpay`, `wavepay`, `bank`, or `other`), and
optionally a shop customer ID, walk-in customer details, discount code, and
payment reference. Send an `Idempotency-Key` header. Prices, line totals,
discount amounts, payment amounts, receipt numbers, cashier, session, and shop
are determined by the backend. Reusing the same key and payload replays the
original sale; using the key for different details returns HTTP 409.

The API recalculates product/variant prices, validates active products and
shop-owned customers, checks stock excluding online reservations, and uses the
shared `InventoryService` to record every sale and return. A full refund is
allowed once per sale. Session close summaries include opening cash, cash
sales, non-cash payments, refunds, expected cash, actual cash, and the
difference. Session, sale, refund, inventory, and audit-log writes are
transactional and tenant-scoped.

## Expense and finance tracking

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/shop/expenses/categories` | Shop member with `expenses.manage` | List this shop's standard expense categories |
| GET | `/api/v1/shop/expenses` | Shop member with `expenses.manage` | Paginated expenses; filter by category, month, date range, or search |
| POST | `/api/v1/shop/expenses` | Shop member with `expenses.manage` | Record an expense |
| GET | `/api/v1/shop/expenses/{expense}` | Shop member with `expenses.manage` | Read a tenant expense |
| PUT | `/api/v1/shop/expenses/{expense}` | Shop member with `expenses.manage` | Update a tenant expense |
| DELETE | `/api/v1/shop/expenses/{expense}` | Shop member with `expenses.manage` | Soft-delete an expense |
| GET | `/api/v1/shop/expenses/summary?month=YYYY-MM` | Shop member with `expenses.manage` | Monthly totals by category |
| GET | `/api/v1/shop/reports/profit?month=YYYY-MM` | Shop member with `reports.view` and `advanced_reports` subscription feature | Monthly revenue, COGS, operating expenses, and profit |

Expense categories are provisioned per shop: rent, salary, electricity,
internet, transport, marketing, supplies, maintenance, and other. Expense
amounts use decimal(15,2). Attachments must be private `expense_document`
files belonging to the current shop; downloads continue to use the authorized
private-file endpoint. The expense API sets `shop_id` and `created_by` from the
authenticated tenant and user, and records changes in the audit log.

The profit report calculates **revenue - cost of goods sold - operating
expenses**. Revenue is net merchandise revenue (line discounts applied,
shipping and tax excluded) from delivered/completed online orders and
completed POS sales. Each new order/POS line snapshots its product or variant
cost at sale time. Existing historical lines without a cost snapshot are
reported as incomplete: COGS, gross profit, and net profit are returned as
`null` instead of presenting a misleading profit; `missing_cost_snapshot_lines`
indicates the number of affected lines.

### Shop reports and exports

All report endpoints require the current shop, `reports.view`, and the
subscription's `reports` feature. Advanced report endpoints additionally
require `advanced_reports`. Report queries always scope by the tenant resolved
from the request; clients cannot select a `shop_id`.

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/api/v1/shop/reports/sales` | Combined, online, and POS sales totals |
| GET | `/api/v1/shop/reports/pos-sales` | POS sale rows and cashier details |
| GET | `/api/v1/shop/reports/online-sales` | Online order rows |
| GET | `/api/v1/shop/reports/expenses` | Expense rows |
| GET | `/api/v1/shop/reports/profit-loss` | Revenue, COGS, operating expenses, and profit |
| GET | `/api/v1/shop/reports/products` | Best-selling products |
| GET | `/api/v1/shop/reports/categories` | Best-selling categories |
| GET | `/api/v1/shop/reports/inventory` | Current stock and available quantity |
| GET | `/api/v1/shop/reports/customers` | Customer order and spending summaries |
| GET | `/api/v1/shop/reports/payments` | Online and POS payment rows |
| GET | `/api/v1/shop/reports/daily-sales` | Sales grouped by day |
| GET | `/api/v1/shop/reports/monthly-sales` | Sales grouped by month |
| GET | `/api/v1/shop/reports/cashier-performance` | POS transactions and net sales by cashier |
| POST | `/api/v1/shop/reports/exports` | Queue a CSV, XLSX, or PDF export |
| GET | `/api/v1/shop/reports/exports/{export}` | Read export status and its authorized private-file URL |

Use `period=today`, `yesterday`, `this_week`, `this_month`, or `last_month`.
For a custom interval, send `period=custom` with `from_date=YYYY-MM-DD` and
`to_date=YYYY-MM-DD`. The legacy profit endpoint also accepts `month=YYYY-MM`.
List reports are paginated. Export requests accept `report` and `format`; large
CSV/XLSX exports stream database rows, while PDF exports are limited to 5,000
rows. Exported files are stored as private report files and are downloaded
through the authorized file endpoint.

## Inventory API

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/shop/inventory` | Shop member with `inventory.view` | Paginated stock summary with search/status filters |
| GET | `/api/v1/shop/inventory/{item}` | Shop member with `inventory.view` | Read a tenant inventory item |
| POST | `/api/v1/shop/inventory/adjust` | Shop member with `inventory.adjust`; transfer also requires `inventory.transfer` | Record a stock change and its history |
| GET | `/api/v1/shop/inventory/transactions` | Shop member with `inventory.view` | Paginated, filterable transaction history |

Inventory identity is determined by the authenticated tenant and the
product/optional variant IDs; `shop_id` is not accepted. A variant must belong
to the selected product and shop. Products that have variants (including
soft-deleted variants) require a variant inventory item. Inventory quantity
and reservation quantities use decimal(15,3); `available_quantity` is always
`quantity - reserved_quantity`. Stock statuses are derived as `in_stock`,
`low_stock`, and `out_of_stock` using the reorder level.

Adjustment payload example:

```json
{
  "product_id": 25,
  "product_variant_id": 61,
  "type": "opening_stock",
  "quantity_change": "12.000",
  "reorder_level": "3.000",
  "reason": "Initial stock count"
}
```

Supported stock transaction types are `purchase`, `sale`, `return`,
`adjustment`, `damage`, `transfer`, and `opening_stock`. Purchases, returns,
and opening stock require positive changes; sales and damage require negative
changes. Adjustments and transfers accept either sign. This schema has no
warehouse/location dimension, so transfer entries represent a signed transfer
into or out of this shop's inventory, not an internal location-to-location
move.

Every transaction captures the actor when available, reference, reason,
quantity before/change/after, and reserved quantity before/change/after.
Stock and ledger writes are atomic. Mutations lock the product and inventory
rows (`SELECT ... FOR UPDATE` on MySQL) and reject negative available stock
unless the product/variant allows backorders. Reservation, release, and
reserved-sale methods on `InventoryService` also write transaction history.
Online checkout and POS implementations should call these same methods and
wrap all line-item mutations for an order in one outer database transaction;
those order/POS endpoints are not implemented yet.

The inventory migration moves existing variant stock into opening-stock ledger
entries and removes the former variant `stock_quantity` column. Run
`php artisan migrate` to apply the schema update.

## Customer CRM API

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/shop/customers` | `customers.view` | Search, filter, segment, sort, and paginate this shop's customers |
| POST | `/api/v1/shop/customers` | `customers.manage` | Create a shop-customer relationship, optionally linked to a registered user |
| GET | `/api/v1/shop/customers/summary` | `customers.view` | Return customer, order-count, and spending aggregates |
| GET | `/api/v1/shop/customers/{customer}` | `customers.view` | Read a customer and the shop's addresses/tags |
| PUT | `/api/v1/shop/customers/{customer}` | `customers.manage` | Update this shop's customer profile |
| GET/POST | `/api/v1/shop/customers/{customer}/addresses` | View/manage permission | List or add a delivery address |
| PUT/DELETE | `/api/v1/shop/customers/{customer}/addresses/{address}` | `customers.manage` | Update or remove an address |
| GET/POST | `/api/v1/shop/customers/{customer}/tags` | View/manage permission | List or add a customer tag |
| PUT/DELETE | `/api/v1/shop/customers/{customer}/tags/{tag}` | `customers.manage` | Update or remove a tag |
| GET/POST | `/api/v1/shop/customers/{customer}/notes` | View/manage permission | List or add a private CRM note |
| DELETE | `/api/v1/shop/customers/{customer}/notes/{note}` | `customers.manage` | Soft-delete a CRM note |

The customer path ID is the `shop_customers.id` relationship, never the global
`customers.id`. A registered account can have separate shop-specific profile
snapshots, addresses, tags, status, and metrics in multiple shops. Contact
changes in one shop do not rewrite another shop's CRM data or the account
profile. Guest CRM records are also supported with a private customer identity
record. Tenant identity always comes from the resolved request context;
`shop_id`, customer code, order metrics, and order timestamps cannot be
provided by callers.

Lists accept the common pagination/search/sort parameters plus `phone`,
`status` (`active`/`inactive`), exact `tag`, and `segment`. Segments are
mutually exclusive: `vip` means lifetime spend of at least 100,000 MMK;
`at_risk` means a non-VIP customer with an order older than 90 days;
`repeat` means a non-VIP customer with at least two orders and a recent order;
`new` means at most one order and no order older than 90 days. The summary
response includes customer count, active count, total orders, total spending,
and the VIP threshold. All spending values are persisted and returned as
decimal strings, not floats.

Customer address defaults are changed atomically within the shop-customer
relationship. CRM notes are private to the shop and record the authenticated
author. `CustomerService::recordCompletedOrder()` is the transactional hook
for the Orders module to update order count, cumulative spending, and last
order time after a real completed order. The Orders module and canonical
`orders` table do not exist yet, so this CRM deliverable does not fabricate
order records or expose a placeholder order-history endpoint; a true order
history API should be wired to that canonical module when it is implemented.
All customer, address, tag, and note lookups are scoped to the current shop;
cross-shop IDs return 404.

## Category API

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/shop/categories` | Authenticated shop member with `shop.categories.view` | Paginated category list |
| POST | `/api/v1/shop/categories` | Authenticated shop member with `shop.categories.manage` | Create category |
| GET | `/api/v1/shop/categories/{category}` | Authenticated shop member with `shop.categories.view` | Read category and active descendants |
| PUT | `/api/v1/shop/categories/{category}` | Authenticated shop member with `shop.categories.manage` | Update category |
| DELETE | `/api/v1/shop/categories/{category}` | Authenticated shop member with `shop.categories.manage` | Soft-delete category without children |
| GET | `/api/v1/storefront/categories` | Public, resolved active shop domain | Paginated active root categories and nested children |

Shop endpoints use the tenant resolved from the request host and never accept
`shop_id` as tenant input. Cross-shop category IDs are returned as not found.
Category slugs are unique within each shop. A parent must belong to the same
shop, and circular parent assignments are rejected. Categories with children
cannot be deleted until their descendants are removed. `status` accepts
`active` or `inactive`; storefront results include only active categories.

Lists use the shared `page`, `per_page` (1–100), `search`, and allow-listed
`sort` parameters. Category sorting supports `name`, `slug`, `sort_order`,
`status`, and `created_at`, with a leading `-` for descending order. Category
images may reference only a category-image file owned by the same shop.

## Centralized file management

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| POST | `/api/v1/files` | Sanctum + category permission; 20/minute | Upload a private or approved public file |
| GET | `/api/v1/files/{file}` | Public files redirect; private files require policy authorization | Redirect to a public storage URL or stream private content |
| GET | `/api/v1/files/{file}/thumbnail` | Public files redirect; private files require policy authorization | Retrieve an image thumbnail |
| DELETE | `/api/v1/files/{file}` | Sanctum + file policy | Delete content and soft-delete its metadata record |

Uploads use `multipart/form-data` with `file`, `category`, and optional
`visibility` (defaults to `private`). Supported upload categories are
`shop_logo`, `product_image`, `category_image`, `customer_document`,
`payment_proof`, and `expense_document`. Only shop/product/category images may
be marked `public`; all other categories are private. The shop is resolved from
the request host or the configured development single-membership fallback; a
client-supplied `shop_id` is ignored. Upload access is checked against the
database role/permission assignments and resolved tenant membership.

The file resource intentionally omits storage paths and internal metadata.
Private downloads use an authenticated stream with no-store caching and safe
content headers. Private thumbnails use the same file authorization policy.
Public files are limited to approved image categories and are served from the
configured public disk. Run `php artisan storage:link` when using Laravel's
local public disk, or configure a public object-storage disk.

Configure `FILES_PRIVATE_DISK`, `FILES_PUBLIC_DISK`, `FILES_MAX_UPLOAD_KB`, and
`FILES_MAX_IMAGE_KB` in the environment. Image processing and thumbnail
generation require the PHP GD extension; images are MIME/extension checked and
dimension/pixel limits are enforced before processing. PDF generation is
provided by `PDFService` for invoices, receipts, and reports. Large documents
can be queued; the queue worker must be running to process those jobs:

```sh
php artisan queue:work
```

Generated PDFs are private and are not exposed through a generation endpoint;
business modules should call the PDF service and authorize access to the
resulting file record.
