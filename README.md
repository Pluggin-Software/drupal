# Drupal

A connector: read and manage accounts on a Drupal site through its
JSON:API (find, create, block, unblock, set or remove roles, read
taxonomy terms). Other modules build on it — they call
`DrupalAPI::for_core($core)` rather than talking to Drupal directly.

## Install

Admin → Integrations → Add an integration, and pick Drupal.

## Set up the Drupal side

- Enable Drupal's core `jsonapi` and `basic_auth` modules.
- The API account needs the "Administer users" and "Administer
  permissions" permissions.

## Set up this side

On the Drupal card, Admin → Integrations, enter:

- **Drupal site address** — exactly the address the site answers on
  (`https://`, and `www` if the site uses it). A redirect is never
  followed; the connection test names the address to use instead if this
  one is wrong.
- **API username** and **API password** — the account set up above.

Then **Test connection**.
