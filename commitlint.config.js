export default {
  extends: ['@commitlint/config-conventional'],
  rules: {
    'body-max-line-length': [2, 'always', 200],
  },
  ignores: [(message) => message.includes('Signed-off-by: dependabot[bot] <support@github.com>')],
};
