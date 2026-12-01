// Stands in for wix-auth: elevate() returns the function, and counts what was elevated.
export const elevated = [];

export function elevate(fn) {
  elevated.push(fn);
  return fn;
}
