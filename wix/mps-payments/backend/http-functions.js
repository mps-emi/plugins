// MPS's webhook: https://<your site>/_functions/mpsWebhook. MPS calls it once a payment is received and when a
// refund ends; the payment is read back from MPS and Wix is told with submitEvent (backend/mps/provider.js).
// If your site already has a backend/http-functions.js, add these imports and post_mpsWebhook to it.
// https://dev.wix.com/docs/velo/velo-only-apis/wix-http-functions/post.md
import { response } from 'wix-http-functions';
import { mpsProvider } from 'backend/mps/wix.js';

export async function post_mpsWebhook(request) {
  const body = await request.body.text();
  const result = await mpsProvider().handleWebhook({ body, headers: request.headers ?? {}, expectedAmount: request.query?.amount });
  return response({ status: result.status, headers: { 'Content-Type': 'text/plain' }, body: '' });
}
