// How MPS shows in the Wix dashboard (Connect, Accept Payments) and at checkout. Wix reads it when the site is
// published. "Powered by MPS" is the name everywhere, in every language.
// https://dev.wix.com/docs/velo/events-service-plugins/payments/service-plugins/wix-payments/payment-provider/get-config.md
export function getConfig() {
  return {
    title: 'Powered by MPS',
    paymentMethods: [
      {
        hostedPage: {
          title: 'Powered by MPS',
        },
      },
    ],
    // Wix requires at least one credentials field. The API key and signing secret live in the Secrets Manager
    // instead, because the webhook (an HTTP function) is never handed these credentials; the site address is what
    // the webhook URL MPS calls is built from (createTransaction has no other way to know it).
    credentialsFields: [
      {
        simpleField: {
          name: 'siteUrl',
          label: 'Site address (https://…), where MPS sends payment updates',
        },
      },
    ],
  };
}
