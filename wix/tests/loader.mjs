// Module resolution hooks for tests/register.mjs.
const stubs = new URL('./stubs/', import.meta.url);
const backend = new URL('../mps-payments/backend/', import.meta.url);
const wixModules = new Set(['wix-fetch', 'wix-secrets-backend.v2', 'wix-auth', 'wix-payment-provider-backend', 'wix-http-functions']);

export function resolve(specifier, context, next) {
  if (wixModules.has(specifier)) {
    return { url: new URL(`${specifier}.js`, stubs).href, shortCircuit: true };
  }
  if (specifier.startsWith('backend/')) {
    const path = specifier.slice('backend/'.length);
    return { url: new URL(path.endsWith('.js') ? path : `${path}.js`, backend).href, shortCircuit: true };
  }
  return next(specifier, context);
}
