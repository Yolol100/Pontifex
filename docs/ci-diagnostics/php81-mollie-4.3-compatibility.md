# CI diagnostic: PHP 8.1 and Mollie 4.3.0

- Observed workflow run: https://github.com/Yolol100/Pontifex/actions/runs/50240001639
- Failed job: WordPress 6.0 / PHP 8.1 (job 154950065577).
- Failed step: Install and audit locked Composer dependencies.
- Relevant error: "Your lock file does not contain a compatible set of packages. Please run composer update."
- Verified PR branch: `dependabot/composer/mollie/mollie-api-php-4.3.0`.
- Its `composer.json` still declares PHP `^8.1`; its lock file selects `mollie/mollie-api-php v4.3.0`, which declares PHP `^8.2`.
- The main branch currently uses Mollie `^3.4` and PHP `^8.1`.

## Decision required

This is a real compatibility conflict, not a transient CI failure. Do not merge the dependency update as-is. The project owner must decide whether to retain PHP 8.1 support (then keep/select a Mollie release compatible with PHP 8.1) or deliberately raise the minimum PHP requirement to 8.2 and update the support policy and test matrix. No runtime code or dependency files were changed in this diagnostic PR.
