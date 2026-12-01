// Stands in for wix-secrets-backend.v2: the Secrets Manager is a map the test fills. A secret that is not there
// throws, as Wix's does.
const values = new Map();

export function setSecrets(entries) {
  values.clear();
  for (const [name, value] of Object.entries(entries)) {
    if (value !== undefined) {
      values.set(name, value);
    }
  }
}

export const secrets = {
  async getSecretValue(name) {
    if (!values.has(name)) {
      throw Object.assign(new Error(`Secret ${name} not found`), { code: 'SECRET_NOT_FOUND' });
    }
    return values.get(name);
  },
};
