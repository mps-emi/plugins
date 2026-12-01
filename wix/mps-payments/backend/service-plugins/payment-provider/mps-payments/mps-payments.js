// The Payment Provider service plugin: Wix calls these when the merchant connects MPS, a shopper places an order and
// the merchant refunds one. The MPS logic is in backend/mps/provider.js.
// https://dev.wix.com/docs/develop-websites/articles/code-tutorials/wix-pay/tutorial-payment-provider-service-plugin.md
import { mpsProvider } from 'backend/mps/wix.js';

export const connectAccount = async (options) => mpsProvider().connectAccount(options);

export const createTransaction = async (options) => mpsProvider().createTransaction(options);

export const refundTransaction = async (options) => mpsProvider().refundTransaction(options);
