// Stands in for wix-payment-provider-backend: submitEvent() records what Wix was told, or fails once when asked to.
export const events = [];
let failure = null;

export function failNextSubmit(error) {
  failure = error;
}

export function clearEvents() {
  events.length = 0;
  failure = null;
}

export default {
  async submitEvent(request) {
    if (failure) {
      const error = failure;
      failure = null;
      throw error;
    }
    events.push(structuredClone(request));
  },
};
