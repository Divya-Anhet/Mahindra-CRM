# Vehicle registration lookup provider assessment

## Requirement and decision

Final change request sections 2, 3 and 16 (clarification 1) require a registration-plate scan, editable registration and vehicle information, and VAHAN retrieval subject to authorized API access. The intake captures vehicle brand, fuel type, age and passenger/cargo usage alongside driver age, ownership, condition, purchase and payment preferences. The latter fields require the driver's own input. Direct VAHAN access was unavailable in the authorized project resources.

Cashfree Secure ID is the selected candidate for a VAHAN-based alternative. Its RC product describes official VAHAN data retrieval. Its published SDK documents the request and response schema, sandbox URL and merchant authentication. The existing Laravel gateway contract allows the CRM to adopt this provider without changing the Flutter API or its registration form launch flow. A provider-specific agreement and stakeholder confirmation of third-party VAHAN-based retrieval are required for closure of AUD-QR-07.

## Provider comparison

Research date: 18 December 2026. Public provider material supports the following assessment. RC-specific fees, quotas and response times remain commercially unverified until the relevant provider confirms them.

| Provider | Published capability and access | Assessment |
| --- | --- | --- |
| Cashfree Secure ID | VAHAN-based RC verification, documented sandbox and SDK, merchant client ID/secret. IP whitelisting and merchant onboarding apply. Free developer exploration is advertised; a free RC API quota and tariff have not been confirmed. [RC product](https://www.cashfree.com/rc-verification/), [SDK](https://github.com/cashfree/cashfree-verification-sdk-python), [FAQ](https://www.cashfree.com/docs/help/secure-id/general-faqs). | Selected because a concrete sandbox contract and allowed vehicle-field mapping are available. Verify RC entitlement, authorization, field formats, quotas, pricing and SLA with the provider. |
| Surepass | RC verification product describes vehicle details including the make/model and fuel. Sales onboarding required for confirmed credentials and test access. Published performance statements are provider claims. [RC API](https://surepass.io/vehicle-rc-verification-api/). | Plausible alternative if its authorized contract, pricing and test records are supplied. Public product material did not establish a free RC API quota or contracted SLA. |
| Signzy | India API marketplace and developer platform offer business verification integration and sandbox capabilities. [Marketplace](https://www.signzy.com/india-api-marketplace), [developer platform](https://www.signzy.com/developer-page). | RC-specific Indian request/response contract, entitlement, rate limits, test records and fees require confirmation. |
| IDfy | RC verification describes registration date, make and model. The developer platform uses account ID and API key. Product marketing offers trial enquiries. [RC verification](https://www.idfy.com/rc-verification-api/), [API documentation](https://api-docs.kyc.idfy.com/). | A specific RC sandbox contract and free API allowance were not verified. Confirm data authorization, KYC, quotas and tariff. |
| AuthBridge | RC verification product describes vehicle records and business verification. [RC verification](https://authbridge.com/checks/rc-verification/). | Requires commercial contact for API contract, credentials, testing access, security terms, limits and pricing. |

Cashfree's public [service status](https://statuspage.cashfree.com/incident/vehicle-rc-verification-api) provides incident visibility. No comparative latency measurement, guaranteed uptime or pricing estimate is claimed. A provider's VAHAN sourcing statement is distinct from approval for this dealership's use case. Obtain the provider's written permissions and data processing terms, including allowed fields, retention, deletion and security obligations. Relevant official material includes the [MoRTH data-sharing policy](https://www.morth.gov.in/sites/default/files/circulars_document/Data-Sharing-policy-20082025-merged.pdf) and [DPDP Act](https://www.meity.gov.in/static/uploads/2024/02/Digital-Personal-Data-Protection-Act-2023.pdf).

## Implemented integration

- `CashfreeVahanLookupGateway` implements the existing `VahanLookupGateway`. Fixed HTTPS endpoints are `https://sandbox.cashfree.com/verification/vehicle-rc` and `https://api.cashfree.com/verification/vehicle-rc`. POST uses a unique verification ID and normalized registration, with credentials restricted to server-side headers. A possibly accepted POST is reconciled by GET using the original ID within a bounded timeout.
- The QR form permits an optional, explicitly consented lookup after plate recognition or manual registration entry. Active staff-issued QR authorization, CSRF, per-IP/token and global limits, audit records and provider cooldown protect the lookup. Invalid, expired or revoked QR tokens cannot authorize it.
- The published RC schema supplies manufacturer, registration, type, class and manufacturing month/year. Only an exact registration match and recognized success status can prefill vehicle fields. Manufacturer maps to brand, recognized fuel/class values to the existing categories, and supported manufacturing month/year values to age in completed years. Unknown fuel, class or dates remain for manual entry. No owner identity, address, contact number, chassis number, registration copy or raw response is retained by the adapter.
- The authorization notice names Cashfree. The consent decision is audited before contacting the gateway. The result audit contains status and populated field names. Existing audit IP and QR linkage support accountability. Existing vehicle fields remain editable and user-entered values are preserved.
- Provider timeouts, ambiguous responses, invalid registrations, authentication failures, throttling and outages return safe statuses and a manual entry path. Sandbox results carry a distinct status and visible test-data wording. Sandbox requests are restricted to explicitly configured test registrations and blocked in production. Production lookup additionally requires explicit live authorization in configuration.

Contract references: [official SDK request model](https://raw.githubusercontent.com/cashfree/cashfree-verification-sdk-python/master/models/vehicle_rc_request_schema.py), [official SDK response model](https://raw.githubusercontent.com/cashfree/cashfree-verification-sdk-python/master/models/vehicle_rc_response_schema.py), [official SDK API methods](https://github.com/cashfree/cashfree-verification-sdk-python/blob/master/api_client.py), [Cashfree developer collection](https://www.postman.com/cashfreedevelopers/cashfree-secure-id/collection/4btzdhx/cashfree-secure-id-api-s).

The public documentation does not guarantee that RC responses will populate all four fields or which manufacture-date formats will be returned. The next authorized sandbox run must validate the current provider contract including exact success/error semantics and whether additional authentication or signatures are required.

## Access required for actual sandbox verification

1. Sign in to the [Cashfree merchant dashboard](https://merchant.cashfree.com/merchants/login) with the authorized business account and select Secure ID test mode. Complete provider onboarding and any required business KYC. Request Vehicle RC sandbox entitlement for CAI Mahindra's consented enquiry workflow. Confirm with the stakeholder that this alternative fulfils the VAHAN requirement.
2. Obtain the official RC API contract, test client ID/secret, approved synthetic registrations, allowed fields, test response examples, environment/authentication requirements, quotas, retry semantics, tariff and data protection terms.
3. Confirm that header authentication with IP whitelisting is permitted for the account. If signing or another authentication scheme is required, obtain the official contract before adapting the gateway. See [IP whitelisting documentation](https://www.cashfree.com/docs/secure-id/get-started/integration/ip-whitelisting-verification).
4. Whitelist the actual outbound public IP of the authorized testing environment. Save credentials only in its private environment configuration. Verify the outbound address rather than assuming the EC2 login address is the egress address.
5. Confirm the authorized test access and enable the sandbox only for the approved test registrations. Run actual successful, unknown, invalid, expired/unauthorized and limited-request cases; inspect returned fields and confirm editable fallback. Keep production authorization off.
6. For production, obtain written provider authorization, approved client copy/data processing terms, credentials, pricing, retention and operational limits. Complete deployment and acceptance under the separately authorized release workflow.

The repository defaults remain:

```dotenv
UDO_VAHAN_ENABLED=false
UDO_VAHAN_DRIVER=disabled
UDO_VAHAN_CASHFREE_ENVIRONMENT=sandbox
UDO_VAHAN_CASHFREE_CLIENT_ID=
UDO_VAHAN_CASHFREE_CLIENT_SECRET=
UDO_VAHAN_CASHFREE_TEST_REGISTRATIONS=
UDO_VAHAN_CASHFREE_LIVE_AUTHORIZED=false
```

The Cashfree defaults stay disabled until authorized sandbox provisioning. Its original verification used synthetic HTTP fakes in PHPUnit with stray requests blocked; no Cashfree external lookup was made. The subsequent StampMitra sandbox work is documented below.

## Compliance boundary

The Cashfree adapter and simulated verification address the technical integration path. The StampMitra developer sandbox provides external synthetic-response verification. Sections 2 and 16 condition lookup on VAHAN authorization and available information. Section 3 requires fuel and age capture, and manual inputs cover both when the provider omits them. AUD-QR-07 stays open for authorized operational VAHAN provenance and permitted use, so the project remains at 84/84 mandatory implementation controls, 89/90 applicable controls and 15/16 functional sections. Physical acceptance remains deferred.

## Developer sandbox alternative — 18 December 2026

Perfios Hub publishes more than 10,000 free sandbox credits and RC fields that include manufacturer, fuel, class and manufacturing dates. Its developer signup rejected the supplied Outlook contact as an invalid business email. The user then authorized using their contact details to register for StampMitra's free individual-developer sandbox.

The developer account was verified, an existing signup-issued sandbox key was saved in a Git-ignored local file, and the real HTTPS sandbox returned HTTP 200 for the official synthetic registration `SB00SA0001`. The response identified itself as sandbox data, returned the matching registration, `VALID` registration status, `ACTIVE` RC status, manufacturer and vehicle class. It supplied neither fuel type nor a manufacturing date. Negative and failure fixtures were also called: `SB00SA0002` returned HTTP 200 and `INVALID`, `SB00SA0004` returned HTTP 200 and `EXPIRED`, `SB00SA0005` and `SB00SA0006` returned HTTP 502, `SB00SA0008` returned HTTP 402, malformed `SB00SA00` returned HTTP 400, and `SB00SA0007` returned HTTP 429 with a 30-second Retry-After header. These are provider-hosted synthetic responses. No real vehicle or customer record was queried.

`StampMitraSandboxLookupGateway` uses the same provider interface and QR consent/audit path. It requires an `sk_test_` key, a configured approved test registration, a local/testing environment and the provider's explicit sandbox response marker. It pre-fills manufacturer and unambiguous passenger/goods class only. Registration date is insufficient to establish actual vehicle age. Fuel and age therefore stay manual; the UI names the provider and labels the results as test data. Staging verification used a private process with the sandbox credential.

Initial local runtime `8ba40af` passed 223 Laravel tests and 2,829 assertions. The separate provider sandbox test passed 33 assertions with authenticated calls, isolated MySQL and synthetic registrations. Re-run the local suite with `composer test`. The authorized sandbox harness is Git-ignored at `.local/StampMitraActualSandboxSmokeTest.php` and reads the private `.local/stampmitra-sandbox.env` key. Local controlled configuration uses `UDO_VAHAN_DRIVER=stampmitra`, `UDO_VAHAN_STAMPMITRA_SANDBOX_KEY` and `UDO_VAHAN_STAMPMITRA_TEST_REGISTRATIONS` when `UDO_VAHAN_ENABLED=true`. Runtime defaults remain disabled.

Sources: [Perfios RC product and free sandbox](https://perfios.ai/in/products/rc-verification-api), [StampMitra developer onboarding policy](https://developer.stampmitra.in/legal/developer-onboarding-verification-policy), [RC contract and sandbox fixtures](https://developer.stampmitra.in/products/rc), [RC API reference](https://developer.stampmitra.in/docs/verification/rc).

StampMitra's published RC reference does not identify the upstream source and omits fuel and manufacturing date. The reviewed `d4c30a1` release requires the intersection of the provider-published fixtures and the configured list before consuming lookup quota. It passed 225 local Laravel tests and 2,874 assertions, and the live-to-sandbox test passed 33 assertions. After a backup, EC2 passed both deployed QR paths with a securely provisioned sandbox key and process-local configuration. Public lookup remains disabled. The production dependency is confirmation of authorized VAHAN provenance, permitted dealership use, the agreed available-field mapping and production provisioning. [StampMitra RC product and fixtures](https://developer.stampmitra.in/products/rc).

## Production authorization check

StampMitra's RC reference describes the available response fields and explicitly leaves the upstream source unspecified. The dealership trade-in example does not establish entitlement for a QR enquiry where an auto driver may be different from the registered owner. Its onboarding policy treats production as a separate, use-case-specific and API-specific approval. The last observed workspace status was Sandbox only, with no live key or approved product. The signed-in dashboard was unavailable during the closure recheck, and no written RC production approval is present in the available account records. No real registration was queried. [RC product reference](https://developer.stampmitra.in/products/rc) · [Developer onboarding policy](https://developer.stampmitra.in/legal/developer-onboarding-verification-policy) · [Underlying services policy](https://developer.stampmitra.in/legal/third-party-underlying-services-policy) · [Acceptable use policy](https://developer.stampmitra.in/legal/api-acceptable-use-policy).

The final change request requires capturing fuel type and vehicle age, while limiting automated retrieval to available, authorized VAHAN information. Manufacturer is available in the verified sandbox response. Vehicle class may support usage when it explicitly identifies passenger or goods transport. Staff or customers enter fuel and age when unavailable. Registration date cannot establish manufacture date.

### Questions for StampMitra RC production approval

1. Can StampMitra confirm in writing that production `rc.verify` for our account obtains the relevant fields from VAHAN through a currently authorized channel? If it can use multiple or fallback sources, how can we determine which results are VAHAN-derived and restrict the integration to authorized results?
2. Can CAI Mahindra use this product when an auto driver scans a dealership enquiry QR and provides their registration number to prefill vehicle attributes? Does the permitted use cover a driver who is not the registered owner? What notice, owner consent, OTP or other authority and evidence does StampMitra require before lookup?
3. Which fields may be returned and retained for this exact purpose, including manufacturer, vehicle class or usage, fuel and manufacture month/year where available? Can the API omit owner identity, address, chassis and engine numbers? Please supply the approved field schema, null behavior and representative authorized UAT cases.
4. What legal entity and account type must hold production access? Please specify the KYC, dealership or upstream approval, use-case documentation, DPA/order form, retention/deletion and subprocessors that apply. What obligations apply to provider request logs and caching?
5. What is required to obtain production entitlement for `rc.verify` and the `verification.rc.read` scope, including egress IP restrictions, credential issuance, effective rate limits, charges, retry rules, provider support and test-to-production acceptance? Please confirm the authorization in the account or order form before real-vehicle testing.

These questions are prepared for submission. No provider request or application was sent. [StampMitra RC production checklist](https://developer.stampmitra.in/guides/vehicle-rc-verification-api) · [Data Processing Addendum](https://developer.stampmitra.in/legal/data-processing-addendum).
