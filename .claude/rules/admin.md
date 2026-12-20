---
paths:
  - "src/admin/**"
  - "src/reports/**"
  - "src/rest/overview-controller.php"
  - "src/rest/structure-order-controller.php"
  - "src/rest/locations-controller.php"
  - "templates/admin/**"
  - "assets/js/admin-*.js"
---

# The admin screens

This file holds the admin screens' rules; the class and function docblocks hold the mechanics (#469).

## Rules

- **The admin is one page, `admin.php?page=waitcast&section=…`** (`Admin\Menu`, #125). A new screen is a section in `Menu::sections()`, never a submenu; a location's parts are tabs at the top of its card, never a second vertical menu. A screen that belongs to another is a section with `under` (#562): the menu does not list it, lights its parent, and both print `partials/section-tabs.php` (Devices, Panel defaults, Device rules).
- **A management screen posts back to itself** (`Admin\LocationsPage`, #44). Forms are handled on the screen's `load-{hook}`, before anything prints: `process()` checks the capability, then the nonce; a refusal renders the same request with the errors and what was posted, so a refused field keeps what was typed. A multi-row form saves the valid rows and marks the rest (`Admin\LocationStructure`, #46), writing only rows of the location the form names. A location tab is one form saved by the side column's Save (#575): rows added in the list post as `new_<kind>s[<key>]` and are created on save, rows to delete post as `delete_<kind>s[]` and go last, and only a refused added row comes back (`assets/js/admin-rows.js`).
- **The models refuse a deletion that would break today**: `Queues::delete()`, `Services::delete()`, and a desk held today on the screen (`LocationStructure::heldToday()`).
- **A pairing code is rendered on the answer to the post that made it** (`Admin\DevicesPage`, #48), never through a redirect, a transient or an address, because the code is not stored.
- **A list a manager orders moves with ↑ / ↓ that save at once** (#340), never an order number posted with a form: `templates/admin/partials/move.php`, through `content/order` or `Rest\StructureOrderController`, both ending in `TableRepository::arrange()`. A tab's save leaves `position` alone, so it cannot undo a move. A new orderable list joins this pattern.
- **Call order is the one exception** (`Admin\CallOrderPage`, #366): the order is one option, not rows, so each ↑ / ↓, Remove and Add is a submit button of the screen's one form and a move saves together with what was typed. Its capability is `waitcast_manage_locations`, the one that edited these settings before #365 moved them, so a Manager keeps the work. **Simulate writes nothing** (`simulate()`), and the test watches every query.
- **A location's own call order goes through the same `compose()`** (`CallOrderPage::saveLocation()`, #367): with an order of its own the general option is never written from there. Its tab shows what the order in force does with leftovers and absent tickets (`CallOrderPage::locationNotes()`, #564), read-only, because those settings live in the order: editing them from a location would change the general order of every location that follows it. A desk's First is its `service_id` column (`Desks::preferred()`); how it serves each service is `Desks::modes()`, kept as exceptions in `waitcast_desk_services`, so a service created later is served in full (#581).
- **A panel's configuration saves only through `Config::save()`** (`Admin\PanelSettings`, #50), so the screen and `PUT devices/{id}/panel` keep one set of rules; Apply to other panels copies the saved configuration, never the posted one (`PanelSettings::copy()`, #287).
- **Reports read only consolidated figures** (`Reports\Consolidation`, `Reports\Report`, `Admin\ReportsPage`, #42, #206), so today never shows until the daily job closes it; the operator tables key on the account id, never a ticket's name. A mean is the summed seconds over the summed count, never a mean of means. `Report::filter()` checks whatever the request sends; the SQL is fixed pieces with every value a placeholder. The screen and the CSV print the same `ReportsPage::table()`, and `ReportsPage::cell()` neutralises a CSV cell that opens like a formula.
- **The Overview's screen and its refresh share one template** (`Admin\OverviewPage`, `Rest\OverviewController`, #213, #288): a change to a card is one partial under `templates/admin/overview/`. A ticket shows by its code, never a name.
- **The content screen holds no item** (`Admin\ContentPage`, #36): `assets/js/admin-content.js` goes through `waitcast/v1/content`. It asks a kind what it can do, never its name (#655): `ContentPage::kinds()` reads `Content\Kinds` into `config.kinds`, a field more than one kind takes carries `data-wc-can`, and a kind's own fields are its entry in `OWN`; `ContentKindDispatchTest` holds the script to it. **The console screen only reads** (`Admin\ConsolePage`, #127), except its Console settings, the pause reasons and the new-ticket alert. Those and Content's Default post image are settings: each saves through the Settings API like the settings screen, so only `manage_options` edits them and a Manager reads them (#547, #566). A setting sits on the screen of what it changes, never on General for want of a better place.
- **What a location calls its queues is `Model\QueueTerm`** (#583): Queue, Sector, Department or Area, from a closed list, because each term's labels are written whole for languages that agree a word with its noun. A label that names the unit on a location's own screen joins every term in `QueueTerm::labels()` (the test holds the keys equal); "queue" as the waiting line, long help texts, the documentation and screens that span locations keep Queue. The issuer takes its own keys (`QueueTerm::ISSUER`) through its state, as the console takes `CONSOLE`.
