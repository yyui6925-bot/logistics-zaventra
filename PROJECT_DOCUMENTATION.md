# Courier operations reference

This document describes the supplied logistics workflows. For the Zaventra setup, current verification, and pending features, see [README](README.md) and [Development progress](DEVELOPMENT_PROGRESS.md).

## 1. Local accounts

Run the local demo seeder with the password you set in PowerShell. Access depends on the signed-in user's company, role, branch, and shipment assignment.

## 2. Key Modules & Operational Features

### A. Consignment Booking & AWB Generation
- **Automatic AWB Sequences**: Atomic allocation with prefix and sequence locking (`AwbGeneratorService`).
- **Dynamic Weight Calculation**: Volumetric calculation `(L × W × H) / 5000` with `chargeable_weight = max(actual, volumetric)` (`WeightCalculationService`).
- **Progressive Tariff Engine**: Zone determination (LOCAL, REGIONAL, NATIONAL), weight slabs, fuel surcharge, handling fees, and GST tax calculation (`RateCalculationService`).
- **Thermal Shipping Labels**: Standard 4×6 inch format with Code-128 barcode, routing codes, sender/receiver particulars, and COD highlight (`/shipments/{id}/label`).
- **Tax Invoices & Consignment Waybills**: Printable multi-copy consignment note (`/shipments/{id}/invoice`).

### B. Hub, Sorting & Linehaul Operations
- **Inbound Scanner Terminal**: Barcode scanning terminal for high-speed parcel arrivals (`/hubs/inbound`).
- **Sorting & Bagging Terminal**: Packaging parcels into destination bags with tamper-evident security seal tags (`/hubs/sorting`).
- **Linehaul Manifest & Dispatch**: Inter-hub linehaul manifests with vehicle, driver, and weight balancing (`/manifests`).
- **Destination Receiving**: Seamless manifest intake and status transition to destination hubs.

### C. Last-Mile Delivery & Mobile Rider Portal
- **Delivery Run Sheets (DRS)**: Batching consignments into sequenced delivery runs for riders (`/delivery`).
- **Mobile Rider App**: Responsive mobile portal (`/agent/deliveries`) equipped with one-touch phone dialer, navigation links, and delivery actions.
- **Electronic Proof of Delivery (e-POD)**: Recipient signature capture, relation, and 6-digit verification PIN/OTP.
- **Exception & Failure Management**: Reason-coded failure logging (customer unavailable, wrong address, door closed).

### D. Reverse Logistics & RTO
- **Automated RTO Trigger**: Automatically initiates Return to Origin when max delivery attempts (3) are reached or upon doorstep customer refusal.
- **Return Tracking**: Generates reverse AWB (`RTO-CX...`) and tracks return transit to the merchant warehouse (`/rto`).

### E. Cash on Delivery (COD) & Escrow Accounting
- **Collection Ledger**: Tracks cash/UPI collected by riders on field delivery (`/cod/collections`).
- **Branch Cash Deposit**: Cashier verification and deposit into branch accounts.
- **Merchant COD Settlements**: Calculates gross COD collected, deducts shipping freight, and generates remittance statements (`/cod/settlements`).

### F. Billing, Invoicing & Double-Entry Ledger
- **GST Invoicing**: Itemized corporate invoicing with tax breakdowns (`/billing/invoices`).
- **Operational Expense Logs**: Fuel, vehicle repairs, and warehouse rent recording (`/billing/expenses`).
- **Chart of Accounts (COA)**: Double-entry ledger (Assets, Liabilities, Freight Revenue, Escrow Payable, Expenses) with trial balance (`/billing/ledger`).

### G. Public Tracking & Merchant REST API
- **Public Tracking Widget**: Live tracking stepper without login (`/track/{awb}`).
- **REST API Endpoints**:
  - `POST /api/v1/shipments/book`: Book consignments with an active merchant API key and an idempotency key or booking reference.
  - `GET /api/v1/shipments/track/{awb}`: Real-time JSON milestone events.
  - `POST /api/v1/rates/calculate`: Calculate a quote for the authenticated merchant.

---

## 3. Automated Test Suite
Run the current automated suite:
```bash
php artisan test --testdox
```
- Volumetric weight calculation
- AWB generator sequence locking
- Rate calculation engine with slabs
- Complete booking workflow
- Hub inbound and manifest dispatch
- Last mile delivery and POD
- Delivery failure and RTO initiation
- REST API shipment booking and tracking

