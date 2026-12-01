// Stands in for wix-http-functions: the response helpers return the response object they describe.
export function response(options = {}) {
  return { status: 200, ...options };
}

export function ok(options = {}) {
  return { ...options, status: 200 };
}
