# Publishing

The SDKs are plain source folders. They are separate from the Vercel apps and are never deployed; a registry release is what makes `npm install` and the like work. Do it once per version, from a clean checkout, after the tests pass.

| SDK | Test | Publish |
| --- | --- | --- |
| `js` | `npm test` | `npm publish --access public` (scope `@incenar`) |
| `python` | `python -m unittest discover -s tests` | `python -m build && twine upload dist/*` |
| `php` | `php tests/run.php` | Push a `v0.2.0` tag to the public `incenar-sdk` repo and submit it once on packagist.org. It reads the `composer.json` at the repo root |
| `ruby` | `ruby test/test_sdk.rb` | `gem build incenar.gemspec && gem push incenar-0.2.0.gem` |

The docs SDKs page reads each registry. A released version switches its card from "Preview" to "Available" and shows the install line within five minutes, with no docs change.
Bump the version in `package.json`, `pyproject.toml` and `__init__.py`, `Client::VERSION`, `incenar.gemspec` and `lib/incenar.rb`, and the User-Agent constants together. PHP takes its version from the git tag.
Ruby on Windows: `winget install RubyInstallerTeam.Ruby.3.3` from an Administrator PowerShell (see `ruby/README.md`).
