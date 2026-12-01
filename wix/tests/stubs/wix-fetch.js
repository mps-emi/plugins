// Stands in for wix-fetch: fetch() is whatever the test (or dev check) set, the fake gateway or the real network.
let handler = null;

export function setFetch(fn) {
  handler = fn;
}

export async function fetch(url, init) {
  if (!handler) {
    throw new Error('wix-fetch stub: no fetch set');
  }
  return handler(url, init);
}
