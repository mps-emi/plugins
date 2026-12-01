// The only file that knows the Wix modules: it hands them to the plain MPS code in provider.js.
//
//   wix-fetch                     https://dev.wix.com/docs/velo/apis/wix-fetch/fetch.md
//   wix-secrets-backend.v2        https://dev.wix.com/docs/velo/apis/wix-secrets-backend-v2/secrets/get-secret-value.md
//                                 (wix-secrets-backend's getSecret is deprecated since 2025-09-07), called elevated
//                                 through wix-auth as Wix's examples do, because Wix calls the plugin and the webhook
//                                 without a site member.
//   wix-payment-provider-backend  https://dev.wix.com/docs/velo/apis/wix-payment-provider-backend/submit-event.md
//
// In a Wix CLI app the same provider is built from the SDK's equivalents instead; provider.js does not change.
import { fetch } from 'wix-fetch';
import { secrets } from 'wix-secrets-backend.v2';
import { elevate } from 'wix-auth';
import wixPaymentProviderBackend from 'wix-payment-provider-backend';
import { createProvider } from './provider.js';

const getSecretValue = elevate(secrets.getSecretValue);

export function mpsProvider() {
  return createProvider({
    fetch,
    getSecret: (name) => getSecretValue(name),
    submitEvent: (request) => wixPaymentProviderBackend.submitEvent(request),
  });
}
