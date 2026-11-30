# PHASE 11A — DEPENDENCY REGISTER & INTEGRATION INVENTORY
**Special Delicacies Restaurant Management & Ordering Platform**
**Auditor Role:** Senior Software Architect, Technical Auditor  
**Date:** November 29, 2026  
**Repositories:** `backend/` and `frontend/`

---

## 1. RUNTIME & SYSTEM ENVIRONMENT DEPENDENCIES

| Runtime Component | Target Requirement | Verified Active Version | Environment Context |
| :--- | :--- | :--- | :--- |
| **Operating System** | Windows Server / Desktop | Windows (Windows 11 / x64) | Host runtime environment |
| **Local Web Stack** | ServBay Local Engine | ServBay Enterprise Environment | `c:\ServBay\www\projects\special-delicacies` |
| **PHP Runtime** | PHP 8.3+ | `PHP 8.4.26 (cli)` (NTS MSVC 2022 x64) | `C:\ServBay\packages\php\current\php.exe` |
| **Node.js** | Node 20+ | `v26.13.1` | Host Node environment |
| **npm** | npm 10+ | `12.2.3` | Node Package Manager |
| **MySQL Server** | MySQL 8.4 | `8.4.11 Community Server` | Local port `3306`, engine `InnoDB` |
| **WebSocket Engine**| Laravel Reverb | `v1.14.0` | Port `8082`, TLS certificates via ServBay SSL |

---

## 2. BACKEND DEPENDENCIES (PHP / COMPOSER)

The following versions were verified from `backend/composer.json` and `backend/composer.lock`:

### 2.1 Production Dependencies (`require`)
| Package Name | Constraint (`composer.json`) | Locked Version (`composer.lock`) | Functional Role |
| :--- | :--- | :--- | :--- |
| `php` | `^8.3` | `8.4.26` (Active Runtime) | Language runtime |
| `laravel/framework` | `^13.0` | `v13.43.0` | Core web framework, routing, Eloquent ORM |
| `laravel/reverb` | `*` | `v1.14.0` | First-party real-time WebSocket server |
| `laravel/sanctum` | `^4.0` | `v4.5.0` | Stateless API token authentication |
| `laravel/tinker` | `^3.0` | `v3.2.0` | REPL console environment for Laravel |

### 2.2 Development Dependencies (`require-dev`)
| Package Name | Constraint (`composer.json`) | Locked Version (`composer.lock`) | Functional Role |
| :--- | :--- | :--- | :--- |
| `fakerphp/faker` | `^1.23` | `v1.24.1` | Mock data generation for factories |
| `laravel/pail` | `^1.2.5` | `v1.2.5` | Interactive CLI log tailing |
| `laravel/pint` | `^1.27` | `v1.32.3` | Opinionated code style fixer for PHP |
| `mockery/mockery` | `^1.6` | `1.6.15` | Mocking framework for PHPUnit tests |
| `nunomaduro/collision` | `^8.6` | `v8.8.4` | Error handler & reporting in console |
| `phpunit/phpunit` | `^12.5.12` | `12.5.45` | Unit and feature automated test runner |

---

## 3. FRONTEND DEPENDENCIES (NODE / NPM)

The following versions were verified from `frontend/package.json`:

### 3.1 Production Dependencies (`dependencies`)
| Package Name | Specified Version | Functional Role |
| :--- | :--- | :--- |
| `@hookform/resolvers` | `^7.0.8` | Zod validation resolver for React Hook Form |
| `axios` | `^1.21.1` | HTTP client for REST API communication |
| `laravel-echo` | `^2.6.3` | Broadcast event listener for WebSockets |
| `lucide-react` | `^1.77.0` | Iconography library for UI components |
| `pusher-js` | `^8.6.0` | Underlying WebSocket transport for Reverb |
| `react` | `^19.3.1` | Core UI rendering library |
| `react-dom` | `^19.3.1` | DOM renderer for React |
| `react-hook-form` | `^7.92.0` | Performant form state management |
| `react-router-dom` | `^7.18.6` | Client-side routing and navigation |
| `zod` | `^4.6.7` | Type-safe schema validation |

### 3.2 Development Dependencies (`devDependencies`)
| Package Name | Specified Version | Functional Role |
| :--- | :--- | :--- |
| `@tailwindcss/vite` | `^4.3.5` | Vite plugin for Tailwind CSS v4 |
| `@types/node` | `^24.19.2` | TypeScript definitions for Node.js |
| `@types/react` | `^19.3.0` | TypeScript definitions for React 19 |
| `@types/react-dom` | `^19.3.0` | TypeScript definitions for React DOM 19 |
| `@vitejs/plugin-react` | `^6.1.2` | Vite plugin for React fast refresh |
| `oxlint` | `^1.90.0` | High-performance JavaScript/TypeScript linter |
| `tailwindcss` | `^4.3.5` | Utility-first CSS styling framework |
| `typescript` | `~7.0.2` | Static type checker (`tsc -b`) |
| `vite` | `^8.3.6` | Modern frontend build tool and dev server |

---

## 4. EXTERNAL INTEGRATIONS & SERVICE DEPENDENCIES

| External Service | Integration Point | Authentication / Security | Status |
| :--- | :--- | :--- | :--- |
| **Paystack** | `PaymentController.php@webhook`, `GatewayPaymentService.php` | Secret Key (`PAYSTACK_SECRET_KEY`), Public Key, Webhook Signing Secret (`PAYSTACK_WEBHOOK_SIGNING_SECRET`) via HMAC SHA512. | **Active & Verified** in test suite (`PaystackWebhookSignatureTest.php`). |
| **Hubtel** | `PaymentController.php@providerWebhook`, `GatewayPaymentService.php` | Client ID, Client Secret, Merchant Account Number. Webhook HMAC verification. | **Active & Verified** in test suite (`HubtelGatewayTest.php`). |
| **Kora** | `GatewayPaymentService.php` | Secret Key, Public Key. JSON webhook signature verification. | **Service Implemented**; verified in `KoraGatewayTest.php`. |
| **Laravel Reverb (TLS)** | `REVERB_HOST="api.special-delicacies.local"`, Port `8082` | App ID, Key, Secret. Local TLS certificates issued by ServBay Root CA. | **Active & Configured** in `.env`. |
| **SMS Gateway** | `SmsOtpDelivery.php`, `UnavailableSmsOtpDelivery.php` | Currently unbound; throws `OtpDeliveryUnavailable`. | **Incomplete** (Stub implementation only). |
| **SMTP / Mail** | `config/mail.php` | `MAIL_MAILER=log` in local development. | **Configured** (Log driver). |

---

## 5. INTERNAL INTER-MODULE DEPENDENCY GRAPH

```
[ RBAC & Users (Staff) ] ─────────+
                                   │
                                   ▼
[ Public Menu & Pricing ] ───> [ Central Order Engine ] ───> [ Reverb Broadcasts ]
                                   ▲             │
                                   │             ▼
[ Customer Accounts ] ─────────────┤       [ Payment Transactions ]
        │                          │             │             │
        ▼                          │             ▼             │
[ Organisations & Orgs ] ──────────┘       [ Gateways ]        │
        │                                  (Paystack/Hubtel)   │
        ▼                                                      ▼
[ Commercial Documents ] ────────────────────────────> [ Payment Allocations ]
(Quotes & Invoices)                                            │
        ▲                                                      ▼
        └───────────────────────────────────────────── [ Credit Ledger ]
```

### Dependency Insights:
1. **Order Engine to Financial Engine:** Currently unidirectional and weak. Orders write raw `payment_transactions`, but do not participate in `payment_allocations` or `customer_credit_ledger_entries`.
2. **Customer to Organisations:** Multi-level dependency (`customers` -> `organisations` -> `organisation_memberships` -> `organisation_membership_permissions`).
3. **RBAC to Administration:** Central dependency. All `/api/v1/admin/*` endpoints strictly depend on `EnsureStaffAccount` and `EnsureUserHasPermission`.
