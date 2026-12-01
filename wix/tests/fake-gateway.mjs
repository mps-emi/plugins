// A fake MPS gateway with the parts of the public API the plugin uses: create, read and refund an internet payment,
// with Idempotency-Key replay, the reference and URL rules, and the answers MPS gives (src/Mps.Payments.Api). Used
// in-process by the tests (as a fetch function) and over HTTP by dev/fake-run.mjs (serve()).
import { createServer } from 'node:http';
import { randomUUID } from 'node:crypto';

const REFERENCE = /^[A-Za-z0-9 ._:/#+-]{0,64}$/;

export function createFakeGateway({ base = 'https://fake-gateway.test' } = {}) {
  const payments = new Map();
  const refunds = new Map();
  const keys = new Map();
  const requests = [];
  const failures = [];
  const fake = {
    payments,
    refunds,
    requests,
    /** The status the next refund is answered with (pending by default). */
    refundStatus: 'pending',
    /** Answer the next requests with these HTTP statuses (0: no answer). */
    failNext(...statuses) {
      failures.push(...statuses);
    },
    /** What the shopper did on the checkout: executed (optionally for less), failed or abandoned. */
    settle(paymentReference, state, amount) {
      const payment = payments.get(paymentReference);
      payment.state = state;
      if (amount !== undefined) {
        payment.amount = amount;
      }
    },
    fetch: async (url, init = {}) => handle(new URL(url), init.method ?? 'GET', init.headers ?? {}, init.body),
    base,
  };

  function answer(status, data) {
    return new Response(data === undefined ? '' : JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } });
  }

  async function handle(url, method, headers, body) {
    const header = (name) => Object.entries(headers).find(([k]) => k.toLowerCase() === name)?.[1];
    requests.push({ method, path: url.pathname, headers: { ...headers }, body: body ? JSON.parse(body) : undefined });
    if (failures.length) {
      const status = failures.shift();
      if (status === 0) {
        throw new TypeError('fetch failed');
      }
      return answer(status, { title: 'fake failure' });
    }
    const auth = header('authorization') ?? '';
    if (!/^Bearer mps_(live|test)_\S+$/.test(auth) || auth.includes('revoked')) {
      return answer(401);
    }
    const test = auth.startsWith('Bearer mps_test_');
    const request = body ? JSON.parse(body) : {};
    const key = header('idempotency-key');
    const replay = (scope, make) => {
      if (key === undefined) {
        return make();
      }
      const id = `${scope}|${key}`;
      const seen = keys.get(id);
      if (seen) {
        return seen.body === body ? answer(seen.status, seen.data) : answer(400, { errors: { 'Idempotency-Key': ['The key was used with another request.'] } });
      }
      const [status, data] = make(true);
      if (status < 300) {
        keys.set(id, { body, status, data });
      }
      return answer(status, data);
    };

    let match;
    if (method === 'POST' && url.pathname === '/api/payments/internet/create') {
      const errors = {};
      if (!Number.isInteger(request.amount) || request.amount < 1 || request.amount > 5_000_000) errors.amount = ['Amount must be 1 to 5000000 cents.'];
      if (request.reference !== undefined && !REFERENCE.test(request.reference)) errors.reference = ['Reference may contain only letters A-Z, digits, spaces and . _ : / # + -'];
      for (const field of ['successUrl', 'failureUrl']) if (!/^https:\/\//.test(request[field] ?? '')) errors[field] = [`${field} must be an absolute HTTPS URL`];
      if (request.callbackUrl !== undefined && !/^https:\/\/[^/]+\.[^/]+/.test(request.callbackUrl)) errors.callbackUrl = ['Callback URL must be an absolute HTTPS URL on a publicly routable host'];
      const result = (asPair) => {
        if (Object.keys(errors).length) return asPair ? [400, { errors }] : answer(400, { errors });
        const paymentReference = `${test ? 'test-' : ''}${randomUUID()}`;
        payments.set(paymentReference, { paymentReference, state: 'pending', amount: request.amount, currency: 'EUR', refundedAmount: 0, reference: request.reference ?? null, request });
        const data = { data: { paymentReference, checkoutUrl: `${base}/checkout/${paymentReference}` } };
        return asPair ? [201, data] : answer(201, data);
      };
      return replay('create', result);
    }
    if (method === 'GET' && (match = url.pathname.match(/^\/api\/payments\/internet\/([^/]+)$/))) {
      const payment = payments.get(decodeURIComponent(match[1]));
      if (!payment) return answer(404);
      const { request: _request, ...visible } = payment;
      return answer(200, { data: visible });
    }
    if (method === 'POST' && (match = url.pathname.match(/^\/api\/payments\/([^/]+)\/refunds$/))) {
      const paymentReference = decodeURIComponent(match[1]);
      return replay(`refund|${paymentReference}`, () => {
        const payment = payments.get(paymentReference);
        if (!payment) return [404];
        if (payment.state !== 'executed') return [409, { title: 'The payment is not paid.' }];
        const left = payment.amount - payment.refundedAmount;
        if (!Number.isInteger(request.amount) || request.amount < 1 || request.amount > left) {
          return [400, { errors: { amount: [`Amount must be between 1 and ${left} cents, what is left to refund.`] } }];
        }
        const refundId = randomUUID();
        const status = fake.refundStatus;
        if (status === 'pending' || status === 'refunded') payment.refundedAmount += request.amount;
        const refund = { refundId, paymentReference, status, amount: request.amount, currency: 'EUR', reason: request.reason, failureReason: status === 'failed' ? 'unknown' : null, cancelableUntil: new Date(Date.now() + 4 * 3600_000).toISOString() };
        refunds.set(refundId, refund);
        return [201, { data: refund }];
      });
    }
    return answer(404);
  }

  return fake;
}

/**
 * Serves a fake gateway over HTTP, with two controls for a dev check: POST /_fake/settle/{reference}/{state}
 * [?amount=] and GET /checkout/{reference} (a page saying which payment it is).
 */
export function serve(port = 0) {
  return new Promise((resolve) => {
    let fake;
    const server = createServer(async (req, res) => {
      const chunks = [];
      for await (const chunk of req) chunks.push(chunk);
      const url = new URL(req.url, fake.base);
      let match;
      if (req.method === 'POST' && (match = url.pathname.match(/^\/_fake\/settle\/([^/]+)\/([a-z]+)$/))) {
        const amount = url.searchParams.get('amount');
        fake.settle(decodeURIComponent(match[1]), match[2], amount === null ? undefined : Number(amount));
        res.writeHead(204).end();
        return;
      }
      if (req.method === 'GET' && (match = url.pathname.match(/^\/checkout\/([^/]+)$/))) {
        res.writeHead(200, { 'Content-Type': 'text/html' }).end(`<!doctype html><title>Fake MPS checkout</title><h1>Fake MPS checkout</h1><p>Payment ${match[1]}</p>`);
        return;
      }
      const response = await fake.fetch(url.href, { method: req.method, headers: req.headers, body: chunks.length ? Buffer.concat(chunks).toString() : undefined }).catch(() => null);
      if (!response) {
        req.socket.destroy();
        return;
      }
      res.writeHead(response.status, { 'Content-Type': 'application/json' }).end(await response.text());
    });
    server.listen(port, '127.0.0.1', () => {
      fake = createFakeGateway({ base: `http://127.0.0.1:${server.address().port}` });
      resolve({ server, fake, url: fake.base });
    });
  });
}
