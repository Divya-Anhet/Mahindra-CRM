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

Use the defaults until authorized sandbox provisioning. The user confirmed no Cashfree Secure ID account and requested local simulation with deployment disabled. All synthetic provider responses are isolated in the PHPUnit suite via Laravel HTTP fakes; stray network requests fail the test. No simulated provider is available as a runtime driver. No external lookup has been performed.

## Compliance boundary

Application adapter and simulated verification address the technical integration path. Genuine provider sandbox access, third-party authorization/acceptance and a successful lookup remain outstanding. AUD-QR-07 stays open, so the project remains at 84/84 mandatory implementation controls, 89/90 applicable controls and 15/16 functional sections. Physical acceptance remains deferred.
