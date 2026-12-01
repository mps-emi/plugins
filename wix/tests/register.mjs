// node --import ./tests/register.mjs …: loads the plugin as a Wix site would, with the Wix modules replaced by the
// stubs in tests/stubs/ and Velo's absolute backend/… imports pointed at mps-payments/backend/.
// registerHooks where Node has it (22.15+), register on older Node (20.6+), which newer Node deprecates.
import * as nodeModule from 'node:module';
import { resolve } from './loader.mjs';

if (typeof nodeModule.registerHooks === 'function') {
  nodeModule.registerHooks({ resolve });
} else {
  nodeModule.register('./loader.mjs', import.meta.url);
}
