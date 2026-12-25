# Purpose

The purpose of the plugin is to simplify the integration of WooCommerce-based online stores with the Yespo platform and to provide all the necessary functionality without manual code intervention.

The plugin implements:

* Automatic transfer of current and historical customer data (contacts) from WooCommerce to Yespo — including creation, update, regular and GDPR-compliant deletion  
* Automatic transfer of current and historical order data from WooCommerce to Yespo — including creation, update, status changes, and deletion  
* Transfer of the product catalog from WooCommerce to Yespo, once the administrator enables it — the whole catalog first, then changes (see [Product Sync](#product-sync))  
* Automatic registration of the store domain in Yespo (to obtain general and web push scripts)  
* Automatic installation of the required scripts (site tracking, push) and the service worker for push notifications on the site  
* Web tracking configuration for collecting user activity on the site (product page views, add to cart, etc.)  
* Optional App Inbox mode of the site tracking script  
* Logging of errors, events, and export status — locally and to Yespo (remote logging)

Below is detailed information about the technical solutions used in the development of the Yespo for WooCommerce plugin

# Multisite

The plugin works on a WordPress Multisite network and on a single site. In a network every site is a separate shop with its own Yespo account: it has its own API key, its own export, marks, flags and tables, and sends only to its own account. This section is an overview; the details are in the sections it links to.

**Activation.** The plugin is activated on each site that needs it (Plugins page of the site). Network Activate, the direct URL and WP-CLI with --network are refused with a message and create nothing; under WP-CLI the plugin that was active on the current site is deactivated first, so activate it there again. See [Plugin installation](#plugin-installation).

**One account per site.** The API key is entered on the plugin page of each site. The key form is shown only when the key is missing, rejected or the account is held by another site; a working key is changed in Yespo (revoke the key, then enter a new one). The registry of accounts keeps one site per account: a second site that uses the same account sends nothing and shows the text "The Yespo account of this site may already be in use on another site…" on its plugin page. A copy of a site made by a duplicator is detected this way and connected with its own key. Not detected: a whole network copied, a site moved to another network, a single site copied to a staging site. See [Multisite: one account per site](#multisite-one-account-per-site) and [Site state](#site-state).

**Initial export and the owner rule.** Each connected site exports its contacts, then its orders, to its own account (see [Historical data export](#historical-data-export)). A user of the network is a member of several sites, so a contact goes to the site that owns it: the site where the user is a customer, or the only connected site the user belongs to, or the site with the user's cart; a user who is not a customer of the site and has a mark on another site is left out. A customer of a site is always exported by that site. Orders always go to the account of the site they were made on. See [Sent marks](#sent-marks).

**Runtime events.** Contact events are sent once, at the end of the request. A profile change goes to the account of every site where the user has a mark (a failure of one account does not affect the others). A new user goes to the site where the user registered, or, when the user is created in the admin, by the CLI or the REST API, to the site that owns the user. A first activity (login, add to cart, saving the account details) goes to the site where it happened. An order goes to the account of the site it was made on. A deletion is recorded and sent in the background by the sender of the pending deletions: deleting a user from the network records it on each site where the user has a mark. A change made where the plugin is not running (a site without the plugin, a request that does not load it) is not caught. See [Real-time data export](#real-time-data-export) and [User deletion](#user-deletion).

**Tracking and web push.** The tracking script is set up per site and per account. Web push works for one Yespo account per host: sites of a subdirectory network share a host, so the first account that registers it gets web push and the others show "Web push is unavailable" with the message of Yespo on the plugin page; a separate web push needs its own domain or subdomain. A web push registered through the API is switched on in the settings of the organization in Yespo. Delivery of tracking events to two accounts on one host is not verified. See [Tracking domain](#tracking-domain), [Site address check](#site-address-check) and [Web push functionality](#web-push-functionality).

**Errors and retries.** A temporary error (no response, 429, 5xx) pauses the account of the site with a growing delay and queues a retry job; a data error (400, failed items) is logged and not retried; a rejected key (401) puts only that site idle. What could not be sent is remembered as a "change not sent" flag of the site and goes out when the site can send again. The per-minute export and the retry jobs run on WordPress cron and Action Scheduler, which start when the site is visited, so a site that nobody visits sends later. See [Pause and retries](#pause-and-retries), ["Change not sent" flags](#change-not-sent-flags) and [Admin notices and status line](#admin-notices-and-status-line).

**Deactivation, archive and deletion.** Deactivating the plugin on a site clears its cron jobs, turns its pending retry jobs into flags and stores the time; the changes made meanwhile are flagged when the plugin is activated again; the queued products stay, and with the product sync on the activation queues the catalog again (see [Product queue](#product-queue)). A site that is archived, marked as spam or deactivated in Network Admin is idle: nothing is sent, the data stays, and a delete recorded meanwhile is sent after the site is restored. Deleting a site drops its tables and sends nothing to Yespo. See [Data update after plugin reactivation](#data-update-after-plugin-reactivation) and [Site deletion (Multisite)](#site-deletion-multisite).

**Update from version 1.2.2.** Every site brings its own data to the current layout on its first load, also when nobody opens its admin; the first site to load starts the network step (it registers the accounts of the sites), and the exports of the sites wait until it is done. A network-activated installation of 1.2.2 shows the super admin a notice that lists the sites to activate one by one. See [Plugin update and data migration](#plugin-update-and-data-migration).

**Uninstall.** The uninstallation goes through every site of the network, also archived ones and sites where the plugin was not active, and removes the plugin tables, marks, flags, options, jobs and the uploads folder of each site and the network options. It sends nothing to Yespo; the data stays in the accounts. See [Plugin uninstallation](#plugin-uninstallation).

**Limits.** The network step of the update handles the sites in portions and resumes after an interrupted request; it was not tested on networks of more than 107 sites. Switching the order storage keeps the marks and flags in both storages. Users with the manage\_woocommerce capability and super admins are handled like any customer; a super admin who is not a member of a connected site is not exported until their first activity there makes that site their owner. The plugin does not move a web push host from one account to another.


# Plugin installation

During plugin installation, the following tables are created in the database:

1. **Prefix \+ yespo\_auth\_log** — this table logs authorizations with Yespo.  
    **Structure:**   
   * id  
   * api\_key – the API key entered by the user for authorization  
   * response – response code received (usually 200 when authorization is successful)  
   * time
   
   The key save and the key check of the plugin page no longer write to it.

2. **Prefix \+ yespo\_contact\_log** — this table logs actions related to users (adding, updating, or deleting).  
    **Structure:**  
   * id  
   * user\_id  
   * action – the type of action performed on the user. delete and erase rows are contact deletions recorded by earlier versions: the pending ones are moved to yespo\_pending\_deletes (see [Plugin update and data migration](#plugin-update-and-data-migration)), the answered ones stay; no new ones are written  
   * yespo – the response code from Yespo for the action; 0 marks a delete or erase of an earlier version that was not sent yet  
   * log\_date – the time the row was written (for a delete or erase of an earlier version with an answer, the time of the answer)

3. **Prefix \+ yespo\_curl\_json** — this table logs all exported data sent to Yespo (users and orders).  
    **Structure:**  
   * id  
   * text – data for each export, recorded in JSON format  
   * created\_at

4. **Prefix \+ yespo\_errors** — this table stores errors that may occur during data export to Yespo.  
    **Structure:**  
   * id  
   * error – error code (e.g., 401\)  
   * time

5. **Prefix \+ yespo\_export\_status\_log** — this table logs export processes, the number of records to export, number exported, and their status.  
    This table is important, as it powers the Contacts and Orders sections of the plugin page and the logic of historical data export.  
    **Structure:**  
   * id  
   * export\_type – the type of data being exported (users or orders)  
   * total – total number of records to export  
   * exported – number of records exported during the current session  
   * status – export process status (active, completed, stopped, error)  
   * code – last response code from Yespo  
   * updated\_at

6. **Prefix \+ yespo\_order\_log** — this table logs exported orders.  
    **Structure:**  
   * id  
   * order\_id  
   * action – the type of operation sent to Yespo (update; delete for an order deleted in Yespo, see [Order deletion](#order-deletion))  
   * status – the response code from Yespo for the given order  
   * created\_at  
   * updated\_at

7. **Prefix \+ yespo\_queue** — this table logs the start and completion of historical user data export.  
    **Structure:**  
   * id  
   * session\_id – export session ID for users  
   * export\_status – the status of each export batch (STARTED – export started, FINISHED – export completed)  
   * local\_status

8. **Prefix \+ yespo\_queue\_items** — this table stores email addresses of users whose data was exported to Yespo.  
    **Structure:**  
   * id  
   * session\_id  
   * contact\_id – email address of the user whose data was exported to Yespo

9. **Prefix \+ yespo\_queue\_orders** — this table is not written any more (it held a row for the order batch being sent). Rows that version 1.2.2 left open are closed when the orders phase of a run starts.  
    **Structure:**  
   * id  
   * yespo\_status – start and end of the export session (STARTED and FINISHED)

10. **Prefix \+ yespo\_pending\_deletes** — this table holds the deletions that are not sent to Yespo yet, one row per deleted item (contacts, orders and products), see [User deletion](#user-deletion), [Order deletion](#order-deletion) and [Product queue](#product-queue). A row is removed when Yespo has answered it.  
     **Structure:**  
    * type – the kind of item (order, product, contact\_delete or contact\_erase)  
    * external\_id – the id of the item in Yespo (the order number, the id of the product or variation, or the user id for the two contact types)  
    * code – the last temporary answer (0 without a response)  
    * rev – grows every time the same deletion is recorded again  
    * created\_at  
    * updated\_at  
    The primary key is (type, external\_id). The table is created by the activation and by the data migration, and re-created when a deletion is recorded and the table is missing.

11. **Prefix \+ yespo\_products\_sync** — the state of the product sync, one row per product or variation, see [Product sync state](#product-sync-state).  
     **Structure:**  
    * product\_id – the id of the product or variation (primary key)  
    * parent\_id – the id of the parent product of a variation, 0 for any other product (index)  
    * status – pending (written before the request), accepted or failed  
    * payload\_hash – the hash of the payload Yespo accepted, to skip a product that did not change; empty for a pending row that never was accepted and for a failed row  
    * tag\_keys – the tag keys of the last accepted send, JSON  
    * run\_id – the full pass that last saw the row, 0 for none (index together with status)  
    * retries – the nightly re-sends of a failed row, 0 when the row is accepted or when a changed product or the visible pass sends it (see [Product Sync](#product-sync))  
    The table is created by the activation and by the step 1.4.0.2 of the data migration, and re-created when a row is written and the table is missing.

12. **Prefix \+ yespo\_products\_queue** — the changed products and variations that wait to be sent, see [Product queue](#product-queue).  
     **Structure:**  
    * product\_id – the id of the product or variation (primary key)  
    * rev – grows every time the product is queued again while its row waits  
    * queued\_at – time of the first change that still waits (index)  
    The table is created by the activation and by the step 1.4.0.3 of the data migration, and re-created when a product is queued and the table is missing.

    The table yespo\_removed\_users of earlier versions (the email of deleted users) is no longer created: the step 1.4.0.1 of the data migration drops it, see [Plugin update and data migration](#plugin-update-and-data-migration).

**Activation:** the tables above are created on the site the plugin is activated on. In a network the plugin is activated one site at a time (see [Multisite: one account per site](#multisite-one-account-per-site)); activating it for the whole network (Network Activate, the direct URL or WP-CLI with --network) is refused with a message and creates nothing. Under WP-CLI the message adds that a plugin that was active on the current site has to be activated there again: WP-CLI deactivates it on that site before it runs the activation hook of a network activation. The plugin does not set anything up when a new site is created.

**Cron jobs** exist only while the site has an API key. They are scheduled (if missing) or cleared (when there is no key) on every load of the site (hook init), never during the activation itself, and are cleared on deactivation:  
     yespo\_export\_data\_cron – every minute (custom interval every\_minute): data export, see [Cron export tasks](#cron-export-tasks)  
     yespo\_script\_cron\_event – hourly: removes yespo\_curl\_json entries older than 30 days and checks the site address against the one the tracking domain and web push were registered for (see [Site address check](#site-address-check))  
     yespo\_remove\_old\_logs – daily: removes old entries from the log file, see [Local log file](#local-log-file)

# Plugin authorization

Authorization in the plugin is performed using the Yespo API Key.

When the plugin page is opened for the first time, an API key input form is displayed. It is generated via JavaScript using the method showApiKeyForm() from the class YespoExportData.

The entered key is sent using the method checkSynchronization() via XMLHttpRequest to the backend, where the hook wp\_ajax\_yespo\_check\_api\_key\_esputnik processes it (key save, below). When the page opens, the method checkAuthorization() asks the hook wp\_ajax\_yespo\_check\_api\_authorization\_yespo about the stored key (key check, below).

**Key save** (hook wp\_ajax\_yespo\_check\_api\_key\_esputnik, function yespo\_save\_settings\_via\_form\_function()). One GET [https://yespo.io/api/v1/account/info](https://yespo.io/api/v1/account/info) with the entered key (method get\_account\_info() of the class Yespo\_Account); the account name and the orgId are read from its answer. A request with a wrong security nonce is answered with a JSON error and the status 403.

* 401 and any other answer that is not 200: "Invalid API key. Please enter a valid API key with Full access permissions. No data will be lost." (method get\_invalid\_key\_text() of Yespo\_Admin\_State, the same text the key form shows after a key check answered incorrect), the key is not saved, the form stays  
* No response (network error, timeout), 429 or 5xx: the answer status is unavailable ("Yespo is unavailable. Please try again later."), the key is not saved and the stored key stays  
* 200: in a network the site first takes the account in the account registry with the orgId of the answer (see [Multisite: one account per site](#multisite-one-account-per-site)); when another site holds it the answer status is account\_taken and the key is refused with nothing saved (in the rare case that another site takes the account between this registration and the save, the key and the orgId stay saved, the answer is account\_taken as well, the site is idle as account\_taken through the registry and the steps below do not run). Otherwise yespo\_options is replaced completely with yespo\_api\_key, yespo\_username and yespo\_orgId; an answer without an orgId stores no yespo\_orgId (never an empty value), registers and releases nothing and closes no export run (the key is saved, the tracking script and web push are set up as usual); the export cron asks for the orgId until it gets one and then registers the site. When the orgId is the same as before, the stored deactivation time (see [Data update after plugin reactivation](#data-update-after-plugin-reactivation)) and the marks are kept and nothing is reset (also when a key of the same account is entered again on a single site, or by the site that holds the account in a network: the pending deletes, the orders window, the flags and the pause stay); with another orgId the marks no longer count (see [Sent marks](#sent-marks)), the account row of the old orgId is released if it points to this site, and the state of the site is reset (method reset\_run\_state() of the class Yespo\_Account: every row of yespo\_export\_status\_log that is not completed, of the types users and orders, becomes completed with the code reset; the run lock, the lock of the cron step and the pending state are removed; the real-time orders export starts again from now, see [Real-time orders data export](#real-time-orders-data-export); the pause of the account is removed, see [Pause and retries](#pause-and-retries); the pending retry jobs of the site are cancelled: a job aimed at this site just ends, a job aimed at another site of the network flags its item there). The same reset runs when the site enters the key of an account whose registry row another site held and the site takes it over (for example a copy of a site that connects with the account of its source after the source has stopped using it, see [Multisite: one account per site](#multisite-one-account-per-site)). A key saved from a 200 without an orgId runs none of this reset. Every key save also deletes the option yespo\_export\_last\_run, so the next daily check does not wait for a time that belongs to another account or another site. The stored states unauthorized and account\_taken are cleared, the cron events are scheduled, the option yespo\_reexport\_pending is set (the initial export starts again and sends what has no valid mark), the tracking script and web push are set up  

**Key check** (hook wp\_ajax\_yespo\_check\_api\_authorization\_yespo, function yespo\_check\_api\_authorization\_function(), called when the page opens; a wrong security nonce is answered with a JSON error and the status 403). In this order: no key – auth no\_key; Multisite and the account of the site is held by another site – auth account\_taken, no request to Yespo, the stored states are not touched; otherwise GET account/info with the stored key: 200 clears the stored state unauthorized and answers auth success; 401 stores the state unauthorized (see [Site state](#site-state)) and answers auth incorrect; any other answer (no response, 429, 5xx, another status) answers auth unavailable and stores nothing. The page shows the key form (with the reason) for no\_key, incorrect and account\_taken, only a message without the form for unavailable, so a stored key is not lost while Yespo is down.

The plugin then uses the saved value for further data transfers to Yespo.

All requests to the Yespo API (https://yespo.io/api/v1/...: account, contacts, orders, products, site domains and script, web push, contact token) are sent by the method request() of the class Yespo\_Api\_Client with wp\_remote\_request(). The tracker (class Yespo\_Web\_Tracking\_Curl\_Request, https://tracker.yespo.io/api/v2) and remote logging (class Yespo\_Logging\_Remote, https://events.yespo.io) keep their own transports. The class has no constructor arguments and keeps no state:

* **Authorization:** Basic with the API key, read from yespo\_options of the current site on every call unless the caller passes the options: only get\_account\_info() of Yespo\_Account called with a key (the key save) and send\_keys() pass the entered key (the key is never kept in an object, so a call inside another site of a network uses that site's key)  
* **Timeout:** 60 seconds by default; 30 seconds for the key check and the key save (get\_account\_info()) and the site script and domains requests; a caller can set its own value with the timeout argument; the runtime contact and order sends and the retry jobs use 10 seconds (see [Cron export tasks](#cron-export-tasks))  
* **Result:** an array with code (HTTP status, 0 when there is no response, for example a network error or timeout), body (decoded JSON as an array, otherwise the response string), raw\_body (the response as received), headers (names in lower case), error (message of the network error, empty otherwise) and retry\_after (seconds from the Retry-After header, given in seconds or as an HTTP date in the form Wed, 09 Dec 2026 15:00:00 GMT; null when absent or not readable)  
* **Helpers:** is\_unauthorized() (401), is\_unavailable() (no response or 5xx), is\_rate\_limited() (429), failed\_contacts() and failed\_orders() (the sent contacts or orders that Yespo rejected in failedContacts / failedOrders: contacts are matched by email, then by phone; orders by externalOrderId). The callers still turn the result into what they handled before: contacts and orders get the status code for orders, DELETE, 400, 429 and 500 (otherwise the response body), and "Error: ..." when there is no response; the key check, the site script and domains, web push and the token callers get the JSON string with message, response\_body and code (the token one without message); when there is no response, the key check and the site script and domains callers get "Error: ..." and the web push and token callers get that JSON with an empty code  
* **Logging:** requests for contacts, orders and the account of the stored key (method get\_account\_info() without a key) are logged as before and only when a response was received: the response is passed to [remote logging](#remote-logging) by export\_data\_dealing() and the request body is written to the table yespo\_curl\_json (see [Exported data log](#exported-data-log)), only for requests that have a body: POST contacts and orders write a row, DELETE contact and the account name GET do not. The client itself logs nothing for a network error or timeout: for contacts and orders the method after\_request() of the class Yespo\_Send\_Queue passes the answer to export\_data\_dealing() (with remote\_log off in the client) and writes a failed attempt without a response as described in [Remote logging](#remote-logging). The other requests (key check, site script and domains, web push, token) are not logged by the client; the events listed in [Remote logging](#remote-logging) are sent by their callers

## Tracking script retrieval

After a successful key save the backend calls the method make\_tracking\_script() of the Yespo\_Web\_Tracking\_Script class. When no script is stored yet, it sends a GET request to [https://yespo.io/api/v1/site/script](https://yespo.io/api/v1/site/script) and then, when no siteId is stored, the method register\_domain() sends a POST request to [https://yespo.io/api/v1/site/domains](https://yespo.io/api/v1/site/domains) (see [Tracking domain](#tracking-domain)). 

After successfully retrieving the script code, it is stored in the yespo\_tracking\_script property within the yespo\_options. On the frontend, the addSuccessMessage() method displays a notification confirming the successful installation of the tracking script.

## Retrieving account name

After this, a request is made to retrieve the Yespo account name. The method getAccountYespoName() of the YespoExportData class is used, which sends a GET request to the backend.

On the server, the request is intercepted by the hook wp\_ajax\_yespo\_get\_account\_yespo\_name. The name is read from the yespo\_username property of the options, which the key save stores from the account/info answer; the handler makes no request to Yespo.

## Initialization of export data count

After receiving a positive response (status code 200), the plugin shows the initial export in the [Contacts and Orders sections](#contacts-and-orders-sections) of the page. On the frontend, the method getNumberDataExport() of the YespoExportData class sends one GET request to the hook wp\_ajax\_yespo\_get\_users\_total\_export. The handler asks the class Yespo\_Export\_Run to start a run when one is pending or something is left to export (see [Historical data export](#historical-data-export)) and answers with the progress of the run. The number of contacts of a run is counted once, at its start, by get\_users\_export\_count() of the class Yespo\_Export\_Users (the selection described there).

## Site state

A site sends nothing to Yespo while the class Yespo\_Site\_State (method get\_idle\_reason()) names a reason. Some reasons are stored states in the site option yespo\_site\_state (not in yespo\_options), the others are read from the site itself. The state unauthorized is stored by the plugin: any 401 answer to a request made with the key of the site (contacts, orders, products, the key check, account, site script, web push and token requests; method set\_unauthorized\_from() of Yespo\_Site\_State, called by after\_request() of Yespo\_Send\_Queue for contacts, orders and products) puts that site idle. The other stored states are only read:

* the site is archived, marked as spam or deactivated in Network Admin (Multisite; such a site keeps its account and the marks of its customers, it only sends nothing)  
* the plugin is not active on the site (Multisite; checked only for a site other than the one the request started on, so a send to another site waits as a flag while the plugin is off there)  
* the Yespo account of the site is held by another site of the network (Multisite, see [Multisite: one account per site](#multisite-one-account-per-site)); this is the first of the account checks, before the stored states, so a copy of a site shows this reason and not the stored state it copied from its source  
* stored states: the key was rejected (401: stored by the plugin, cleared by a key save and by a 200 of the key check) and the Yespo account is used by another site  
* a runtime 401 does not pause the historical export: the item in flight gets a "change not sent" flag when it has a valid mark (a contact or an order sent before), the flags in a bulk send stay as they are, and the run of a historical export that gets a 401 ends with the status error and the code 401  
* there is no API key  

While a reason applies, the export cron does nothing except the local cleanup, no runtime event (profile, login, deletion, cart, purchase, orders) is sent, the tracking script and web push scripts are not printed, the storefront AJAX actions (cart, web ID, App Inbox token) answer empty, and the admin actions that start or resume an export or install a script answer with the reason. The key form and the key check keep working. Saving a valid key clears the rejected-key and account-used-by-another-site reasons. Every send class also checks the state before sending (the methods gate() and run\_for\_site() of Yespo\_Site\_State), so an entry point that forgot to check still sends nothing.

When WooCommerce is not active (or not loaded in the current process) the site is not idle: only what needs WooCommerce is skipped, checked with class\_exists('WooCommerce') right before that code. Orders (cron export, historical export, runtime order) are not selected and their marks and cursors stay as they are; the tracker events for category, product, cart and purchase are not collected (the tracker script, login events and web push stay); a contact with a billing or shipping state is not sent, because the state name comes from WooCommerce (a contact without a state is sent). In the historical contacts export such contacts are counted as processed and the cursor passes them. No retry job is queued without WooCommerce.

While the data of a site is migrated after a plugin update, only the export waits and the site is not idle, see [Plugin update and data migration](#plugin-update-and-data-migration).

Every refusal is written to the [local log file](#local-log-file) with the entry NOT SENT, the place and the reason, at most once an hour per place and reason.

## Admin notices and status line

No admin page load calls Yespo. The notice that asked the account/info endpoint on every admin page and wrote a row to yespo\_auth\_log is removed (the table is no longer written; it stays until the plugin is deleted), and plugin-admin.js, which checks the stored key through the key check, is enqueued on the plugin page only (hook suffix toplevel\_page\_yespo-cdp, version by the modification time of the file, together with its yespoVars localization). The key check of the plugin page is the only call that is made when a page opens.

* **Notices** (hook admin\_notices, function yespo\_admin\_notices\_function(); texts from yespo\_get\_admin\_notices()): shown on every admin page of the site except the plugin page, only to users with manage\_options (a shop manager sees none), and built from stored state only (the class Yespo\_Admin\_State): the key was rejected (points to the key form), the account may be used by another site (the text does not say that another site holds it, a copy of a site included), Yespo is unavailable while the pause of the account lasts (option yespo\_send\_pause, see [Pause and retries](#pause-and-retries)), web push is unavailable (the message of Yespo as stored), the tracking domain is not registered (the message of Yespo), and the site address changed (it only asks to contact Yespo support to check the events from the new address). A site without a key has no notice, as before; an idle site shows its reason only. The address notice has a link with a nonce (admin\_init, function yespo\_dismiss\_address\_changed\_function()) that marks the stored change as dismissed in yespo\_address\_changed (the hourly address check does not store it again), and a key save clears it  
* **Product sync notice** (the same hook): "Product sync with Yespo is off. Choose the brand source and enable it to send your products." with a link to the plugin page. Shown to users with manage\_options while the site can send, WooCommerce is active, the orgId of the account is known and the [product sync](#product-sync) was never enabled (ever\_enabled); after the first Enable it does not come back, also not after Disable or another account. The close button stores the orgId of the site in the user meta {blog prefix}yespo\_product\_sync\_notice (AJAX action yespo\_dismiss\_product\_sync\_notice with its nonce, manage\_options; script assets/build/plugin-notices.js, loaded only while the notice is shown), so the notice is closed per user and per site, and for that account only. The uninstallation removes this user meta of every site, and deleting a network site removes the one of that site (see [Plugin uninstallation](#plugin-uninstallation) and [Site deletion (Multisite)](#site-deletion-multisite))  
* **Status line** (method get\_status\_lines() of the class Settings\_Page, printed by backend/views/settings.php in PHP above the area drawn by JavaScript): connected, or why the site is idle; the pause of the account until a time of the site; the data update after a plugin update (class Yespo\_Migration); changes waiting as "change not sent" flags (method has\_flags() of Yespo\_Change\_Flags, one EXISTS query per storage); the tracking domain Yespo holds (or that it is not registered) and web push (unavailable with the message of Yespo, or registered: the script is stored and the service worker file exists, the same check as the one of the plugin page; method get\_webpush\_line() of Yespo\_Admin\_State). The answers of the page requests (key check, key save, "Try again", the poll of the 500 labels) carry the same web push line (webpush\_line), and the page script shows it in the status line and shows one web push message at a time: a success message, the "Try again" form, or the unavailable line, never two of them. Only local reads, no request to Yespo; the state of web push and tracking is not shown for an idle site. The first line, the pause and the data update (method get\_sending\_lines() of Yespo\_Admin\_State, the same for the page and the answers) follow the sending without a reload: the page script applies them from every progress answer of the [Contacts and Orders sections](#contacts-and-orders-sections) (status\_lines). While such an answer reads the site as idle, the other lines are hidden; they are back when it sends again (lines that were not printed with the page appear after a reload)  
* **Page requests:** Pause answers the full progress of the run and the page shows it as the progress poll does; a refused Pause or Resume (for Resume: the site is idle, the data is being updated) shows the message of the answer in the section of the running phase, until the status or the phase of the run changes, and leaves the run as it is  

# Data export to Yespo

Contacts (POST and DELETE https://yespo.io/api/v1/contact, POST https://yespo.io/api/v1/contacts) and orders (POST https://yespo.io/api/v1/orders) are sent by the class Yespo\_Api\_Client. The body of a POST request is written to the table yespo\_curl\_json (DELETE has no body, so no row) and the response is passed to remote logging. Runtime sends and retry jobs use a 10 second timeout, a temporary error starts the pause and the retries described in [Pause and retries](#pause-and-retries), and network errors and timeouts are written to the remote log by the job or the export batch, see [Remote logging](#remote-logging). Details of the client — see [Plugin authorization](#plugin-authorization).

## Fields mapping

### User Mapping

User mapping is performed in the Yespo\_Contact\_Mapping class. The following fields are prepared for sending to Yespo:

* **\*email** – received from billing\_email  
* **externalCustomerId** – user ID  
* **firstName** – received from billing\_first\_name, fallback shipping\_first\_name, empty if absent  
* **lastName** – received from billing\_last\_name, fallback shipping\_last\_name, empty if absent  
* **region** – received from billing\_state, fallback shipping\_state, fallback billing\_country, fallback shipping\_country, empty if absent  
* **town**– received from billing\_city, fallback shipping\_city, empty if absent  
* **address** – received from billing\_address\_1, fallback shipping\_address\_1, fallback billing\_address\_2, fallback shipping\_address\_2, empty if absent  
* **\*sms**– received from billing\_phone, fallback shipping\_phone, empty if absent  
* **postcode** – received from billing\_postcode, fallback shipping\_postcode, empty if absent  
* **languageCode** – received from locale meta field, fallback the main language of the site (Yespo\_Contact\_Mapping::get\_site\_language(): the translation provider, otherwise the locale of the site, not of the user of the request; see [Product mapping and catalog rules](#product-mapping-and-catalog-rules)), empty if absent

First and last names are checked by the class Yespo\_Contact\_Validation with the same rules as Yespo: 1 to 40 characters (leading and trailing spaces ignored), letters of any script, at most 3 digits in total and a letter in every word, an underscore, an apostrophe or hyphen only inside a word, a dot only at the end of a short word (Jr.); digits only, emoji, other special characters, tabs and no-break spaces are refused. A name that fails the check is sent as a space for a contact (Yespo would reject the whole contact request with it) and is left out of an order.

The **email** and **sms** are passed to Yespo using the **channels** array, where **type** specifies the data type (email, sms) and **value** contains the value.

### Order Mapping

Order mapping is performed in the Yespo\_Order\_Mapping class. The following fields are prepared for sending to Yespo:

* **externalOrderId** (required) – order ID, received via get\_id() method  
* **externalCustomerId** – user ID, received via get\_user\_id() method, empty if absent  
* **totalCost** (required) – received via get\_total() method  
* **status** (required) – received via get\_status() method. WooCommerce to Yespo statuses mapping:  
  * 'processing' and 'on-hold'- IN\_PROGRESS  
  * 'failed', 'cancelled', 'trash', and 'refunded'- CANCELLED  
  * 'completed' \- DELIVERED  
  * By default (if none of the listed statuses apply), INITIALIZED is sent  
* **date** (required) – received from yespo\_order\_time, fallback get\_date\_created() method, then get\_date\_modified() (WooCommerce API, both order storages)  
* **currency** (required) – received via get\_currency() method  
* **email** – received via get\_billing\_email() method, empty if absent  
* **phone** – received via get\_phone\_number() method, empty if absent  
* **firstName** – received via get\_billing\_first\_name() method, fallback get\_shipping\_first\_name(), empty if absent  
* **lastName** – received via get\_billing\_last\_name() method, fallback get\_shipping\_last\_name(), empty if absent  
* **shipping** – received via get\_shipping\_total() method, empty if absent  
* **discount** – the discount total of the order (get\_discount\_total()), empty when it is 0 (version 1.2.2 never sent it)  
* **taxes** – the total tax of the order (get\_total\_tax()), empty when it is 0  
* **source** – received via get\_created\_via() method, empty if absent  
* **paymentMethod** – received via get\_payment\_method() method, empty if absent  
* **deliveryAddress** – received via get\_delivery\_address() method, empty if absent  
* **deliveryMethod** – the name of the first shipping item of the order, empty if absent  
* **additionalInfo** – received via get\_customer\_note() method, empty if absent

One function builds the order entry for every send: order\_bulk\_woo\_to\_yes() of the class Yespo\_Order\_Mapping (the single send order\_woo\_to\_yes() wraps its result into "orders"), so the single send, the bulk export and the "change not sent" flags send the same data. An order that has no customer (a guest), no email and no phone is not sent (the single send and the retry mark it as sent, the flags drop its flag); an order of a registered customer is sent even without email and phone. An order that cannot be read is skipped.

#### Order Items

* **externalItemId** (required) – the variation ID (get\_variation\_id()) for a product variation, otherwise get\_product\_id(). The same ID is used for category, url, imageUrl and description  
* **name** – received via get\_name() method  
* **category** – received from product\_cat taxonomy  
* **quantity** (required) – received via get\_quantity() method  
* **cost** – received via get\_subtotal() method  
* **url** – received via get\_permalink() function  
* **imageUrl** – received via wp\_get\_attachment\_image\_src() function  
* **description** – received via get\_short\_description() method, empty if absent

## Sent marks

A mark tells the export that a contact or an order has already been sent to the Yespo account of the site:

* Contact mark: the user meta key {blog prefix}yespo\_contact (wp\_yespo\_contact on the main site, wp\_2\_yespo\_contact on site 2). A user of a network has one such key per site.
* Order mark: the order meta sent\_order\_to\_yespo, in the order storage of the site.
* The value of both is the orgId of the Yespo account (yespo\_orgId in yespo\_options). A mark counts only when its value equals the current orgId of the site, so a site connected to another account is exported again in full. Marks of version 1.2.2 (the value true, the Yespo contact id) are not counted: the contact marks are not converted, so every connected site exports its contacts again after the update; the order marks true are converted to the orgId by the data migration of the update (see [Plugin update and data migration](#plugin-update-and-data-migration)), so those orders are not sent again. The contact id is no longer written and is not read anywhere.
* A site without an orgId marks nothing, and its historical export does not run until the orgId is saved (see [Cron export tasks](#cron-export-tasks)).
* The marks are read and written by the class Yespo\_Marks with SQL: an existing row is updated, a missing one is inserted, and only for users and orders that exist (the meta tables have no unique key). Orders are marked in the order storage in use: wc\_orders and wc\_orders\_meta with the high-performance order storage, posts and postmeta otherwise. The plugin writes the authoritative storage first and the other one only after that write succeeded, and there only for the orders that already have a row in it (also when WooCommerce does not keep the storages in sync, because it does not copy meta written by SQL later), so a later switch between the storages finds the marks (and the "change not sent" flags) in the new one. Refunds and checkout drafts are not orders for the export and get no mark.
* The plugin declares itself compatible with the WooCommerce feature custom\_order\_tables (hook before\_woocommerce\_init in yespo.php).
* The meta yespo\_bad\_request of version 1.2.2 (a 400 answer) is no longer written or read; the update removes it.

## Historical data export

The initial export of a site is one run: the contacts first, then the orders. A run is the pair of rows (type users, then type orders) in the table yespo\_export\_status\_log. The class Yespo\_Export\_Run starts, continues and finishes it on the server, so it needs no open admin page. The cron job (see [Cron export tasks](#cron-export-tasks)) calls tick() of that class every minute.

### Run start and lock

try\_start() of the class Yespo\_Export\_Run starts a run. It is called by the cron job and by the plugin page when it is opened, and it refuses when:

* the data of the site is migrated after a plugin update, the site does not send (see [Site state](#site-state)), the site has no orgId yet  
* a run is open: the latest users row is active, stopped, or ended with an error that can be continued (no response, 401, 429, 5xx); an orders row counts only when it is newer than that users row  
* nothing is pending and the last run was less than a day ago (see below; the cron job and the page follow the same rule), or nothing is left to export  
* another process took the run lock

A run starts when the option yespo\_reexport\_pending is set (key save, a key replaced by a key of another account, the data migration of an update, a reactivation of a site with a key), or, when the last run ended more than a day ago, when something is left to export: a contact without a valid mark that the selection finds (below) or an order without a valid mark (see [Sent marks](#sent-marks)). The cron job and the page open follow this rule alike, so a page open does not start a run that the cron job would not start. The page also puts a run that waits in an error that goes on by itself (for example the rejected key, after a valid key is saved) back to work. The time of the last run is stored in the site option yespo\_export\_last\_run (also when the check found nothing). The start sets the cursors back to the beginning, closes the rows of an older run (status completed, code reset), counts the contacts of the run once (COUNT of the selection), writes the users row (status active) and removes yespo\_reexport\_pending. Every other check (page open, daily check, "contacts remain") is an EXISTS with LIMIT 1, never a count.

Two processes cannot start or continue the same run: the run lock is the site option yespo\_export\_lock (the time it expires), written with INSERT IGNORE. It lasts two hours and every step of the run extends it; a lock whose time has passed is taken over by a compare-and-set UPDATE. A second option yespo\_export\_tick (five minutes) keeps two cron processes from working on the run at the same time; it is removed after every tick and by the reset of a new account. finish() removes the run lock and stores the time of the last run.

### Historical users data export

1. **Selection** (method get\_bulk\_users\_object() of the class Yespo\_Export\_Users): the ids of up to 2000 users with an id greater than the cursor yespo\_highest\_exported\_user (read from the database at the start of every step, not from the options cache of the request), in the order of the id:  
   * the user is a member of this site (the meta {blog prefix}capabilities exists, any role)  
   * and has no valid mark {blog prefix}yespo\_contact of this site  
   * in a network, and only for a user who is not a customer of this site (a customer is a user with an order of this site, that is not a refund, a draft or a child order), a contact goes to the site that owns it: the site where the user is the only member among the connected sites, or the site whose persistent cart (\_woocommerce\_persistent\_cart\_{blog id}) the user has; a user who is a member of several connected sites and has no cart on this one is left to the others. A user who already has a valid mark on another site of the network that has an orgId is left out as well. A customer of a site is always exported by that site  
   * a site is connected when it holds its account in the registry and the plugin is active on it  
   * every test is a lookup of one meta key (a subquery with LIMIT 1 for the user id, joined by AND and OR), so the query uses the index of the meta table on the key and the user id and not a scan of the key for all users  
2. **Batch formation and sending:**  
   * Data is mapped using the method create\_bulk\_export\_array() of the class Yespo\_Contact\_Mapping; a contact with a state is left out without WooCommerce (not sent, not marked, the cursor passes it)  
   * Sending is performed by the method export\_bulk\_users() of the class Yespo\_Contact to POST [https://yespo.io/api/v1/contacts](https://yespo.io/api/v1/contacts)  
   * A tick sends at most three batches or for 7.5 seconds, as before  
3. **API response handling** (the answer is a result code of export\_bulk\_users(): RESULT\_SENT, RESULT\_DATA, RESULT\_REFUSED, RESULT\_TEMPORARY, RESULT\_UNAUTHORIZED):  
   * 200 with asyncSessionId: the contacts get the mark {blog prefix}yespo\_contact (value orgId) except those named in failedContacts (matched by email, then by phone, the method failed\_contact\_ids() of the class Yespo\_Api\_Client, shared with the flag sender); a "change not sent" flag is removed only from the marked ones; a row with the status FINISHED is written to yespo\_queue (no import status request); the cursor moves to the last id of the batch  
   * 400, any other answer that is not a success, a 200 without asyncSessionId, or a failed write of the marks: a data error, nothing is marked, the cursor moves on, the next batch follows (the contacts are not sent again every minute)  
   * No response, 429, 5xx: the batch is not marked, the cursor and the counters stay, the pause of the account is set (see [Cron export tasks](#cron-export-tasks)) and the batch is written to the remote log. The next attempt occurs after the pause  
   * 401: the run ends with the status error and the code 401, the cursor stays and the site is idle (see [Site state](#site-state)); after a valid key is saved the run goes on from the cursor  
4. **Progress:** the row stores the status, the code, the total and the exported count. A Pause pressed during a step is kept (the status is written only while it is active), and Pause changes only a row that is still active, so a row that a step has just completed is not turned back  
5. **End:** an empty batch or a batch of less than 2000 contacts ends the phase, the cursor goes back to 0 and the row becomes completed

### Historical orders data export

When the users row is completed, the orders phase starts in the same run: the method add\_orders\_export\_task() of the class Yespo\_Export\_Orders adds a row of type orders whose total is the number of orders the selection finds at that moment (count\_unexported()); when it is 0, or WooCommerce is not loaded, a completed row with the total 0 is added (percent reads 100) and the run is finished. Rows of yespo\_queue\_orders that version 1.2.2 left open are closed at the same moment. The cron job continues the active row every minute, with up to 3 batches or 7.5 seconds per step; a run paused by the administrator is not continued and a Pause pressed during a step is kept (the step writes its counters but not its status). A key of another account saved while a step runs stops that step before its next batch.

1. **Start conditions:**  
   * There are orders to send (see the selection below); the daily check is the method has\_unexported\_orders(), an EXISTS on the same condition  
   * The site has an orgId, the account is not paused after a temporary error and the run is not stopped  
2. **Order retrieval (selection):** 1000 order ids per batch are selected from the order storage in use (parent shop orders only: no refunds or checkout drafts, any status) with ids greater than the cursor yespo\_highest\_exported\_order, created more than 5 minutes ago, without a valid mark sent\_order\_to\_yespo (see [Sent marks](#sent-marks)), without the flag of a deleted user and not anonymized by WooCommerce (see [Orders of a deleted user](#orders-of-a-deleted-user); the piece not\_removed of Yespo\_Marks::get\_order\_sql()) and with someone to attach them to: a registered customer, a billing email or a billing or shipping phone (the piece reachable of Yespo\_Marks::get\_order\_sql()). A guest order with none of them is not selected, it goes with a later run once the data is added. The cursor is reset to 0 when a run starts and is set to the last id of every batch  
3. **Sending:** data is mapped by create\_bulk\_order\_export\_array() of the class Yespo\_Order\_Mapping and sent by create\_bulk\_orders\_on\_yespo() of the class Yespo\_Order to POST [https://yespo.io/api/v1/orders](https://yespo.io/api/v1/orders). An order the builder leaves out (no customer, no email and no valid phone, or an order that cannot be read) is not sent and not marked; it is written to the local log (throttled), counted as processed in the progress and selected again by every run  
4. **API response handling:**  
   * 200: the sent orders are marked (value orgId) except those listed in failedOrders (matched by externalOrderId), which are not marked, are written to the local log and are sent again by the next run; the "change not sent" flags of the marked orders are cleared; the batch is logged in yespo\_curl\_json and yespo\_order\_log; the cursor moves on  
   * 400 and other 4xx (a data error), or a batch with nothing to send: nothing is marked, the answer is written to the local log (the mark yespo\_bad\_request is no longer written), the cursor moves on and the next run sends the orders again  
   * No response, 429, 5xx: nothing is marked, the cursor and the counters stay, the pause of the account is set and the batch is written to the remote log. The next attempt occurs after the pause  
   * 401: the run ends with the status error and the code 401, the cursor and the counters stay, the site is idle (see [Site state](#site-state)); a working key continues the run  
5. **End:** when the selection has nothing after the cursor, the row becomes completed, the cursor goes back to 0 and the run is finished (finish()). The orders phase does not start a new contacts phase; the next run is started by the page, the pending state or the daily check. Orders that are left out by the builder or rejected by Yespo stay unmarked, so the daily check finds them and starts a run that may send nothing  

The orders that Yespo did not take are not re-sent by a separate task (version 1.2.2 re-sent the unmarked orders changed since the last export): the next run or the daily check sends them again.

### Contacts and Orders sections

The plugin page shows the two phases of the run as two sections, printed by backend/views/export-sync.php under the area that plugin-admin.js draws and above the product sync section, in the same look (classes yespoSync\*, drawn by yespoRenderSyncBlock()). Orders is there only while WooCommerce is active or a run of the orders is open (running, paused or in an error). Both are hidden while the site has no key, and a key save shows them without a reload. The class YespoExportSync of plugin-admin.js draws them; the browser does not start or continue anything:

1. **Page load:** the state comes with the page in yespoVars.exportSync (get_progress() of the class Yespo\_Export\_Run and the texts that depend on the state); printing it starts nothing. After its key check getNumberDataExport() of the class YespoExportData sends one request (hook wp\_ajax\_yespo\_get\_users\_total\_export): the handler calls try\_start() and answers with get\_progress(), which the sections show. A key save sends the same request
2. **The data:** get\_progress() answers status (none, active, stopped, error, completed), phase (contacts, orders), code, total, exported and percent of the run; connected, idle\_reason; pause\_text (the account waits after a temporary error) and migrating\_text (the data is being updated after a plugin update), the same texts as in the [status line](#admin-notices-and-status-line), both empty on an idle site; pause\_left (seconds until the pause ends, 0 without one), woocommerce (WooCommerce is active) and status\_lines (see [Admin notices and status line](#admin-notices-and-status-line)); and blocks: contacts and orders, each with its status and counters (total, processed, left, formatted for the page; null without a run). They are read from the status rows, nothing is counted and Yespo is not asked. An orders row older than the last contacts row belongs to an earlier run, so the orders read as not started
3. **What a section shows:** Not started, In progress, Paused or Complete; Total / Processed / Left of the current or the last run (processed counts what was handled, items Yespo rejected included, and is never shown above total: a run taken over from version 1.2.2 can count some items twice, the status row keeps that number), with a note on a complete one that the numbers are of the last export. The buttons and notices are in the section of the running phase: Pause; the paused text with Resume; the pause of the account (the row stays active meanwhile); a run in an error shows its message with *Contact Support* and *Resume* (no Resume for a rejected key). The pending data update is told in Contacts. On an idle site the status, the errors, the notices and the buttons are hidden, the counters stay; a rejected key (unauthorized) also puts an error icon and "Invalid API key." at both titles. An open run of the orders without WooCommerce keeps the Orders section with its status and counters and a text that the export of orders can continue when WooCommerce is active again; there is no Pause or Resume, no pause notice and no error message (except for a rejected key), since nothing can move the run
4. **Polling:** the hook wp\_ajax\_yespo\_get\_process\_export\_users\_data\_to\_esputnik is asked every 5 seconds, one request after another, while the run is active, the site is not idle and the run can move (not an orders run without WooCommerce), and while the data of the plugin is being updated; once when a pause of the account ends (after pause\_left seconds); up to three more times when the run reads as completed in the phase contacts (the row of the orders may not be there yet); and once when the key check of the page disagrees with idle\_reason or the request of step 1 got no answer. These reads start nothing and ask Yespo nothing. A request without an answer, with a server error or with an unreadable answer is repeated after 5 seconds, another refusal stops the polling with its message. An answer older than the last request or action is dropped. Every answer updates the status line; at the first one that reports a rejected key the product sync section reads its state if it does not show it yet; the other way round, the sections read the progress when the product sync status is the first to report it. A message of a poll that was refused stays; an empty answer to the request of step 1 shows "The request failed…" and the progress is read (no message when a later request was sent meanwhile, and it is not kept beside a completed run)
5. **Pause / resume:** the buttons call the hooks that run stop() and resume() of the class Yespo\_Export\_Run (the rows of the run are set to stopped and active); the Pause hook answers the progress as in step 2 and the page shows it; after a Resume the page sends the request of step 1 again; a refusal shows its message (see [Admin notices and status line](#admin-notices-and-status-line)). A stopped run is not continued by the cron job and no new run starts while it is stopped. Pause also applies to a run that is waiting after an error that goes on by itself (no response, 429, 5xx) and to the moment between the contacts and the orders (the row of the orders is then created paused); Resume continues it  

## Real-time data export

### Real-time users data export

The class Yespo\_Contact\_Events (registered in functions.php) records contact events and sends them once, at the end of the request. The hooks send nothing themselves:

1. **Events recorded:** a profile change (the hooks profile\_update, woocommerce\_update\_customer, woocommerce\_save\_account\_details, woocommerce\_customer\_save\_address); a new user (user\_register, wpmu\_new\_user, and add\_user\_to\_blog when an administrator adds a user to a site); a first activity (wp\_login, after\_password\_reset, woocommerce\_add\_to\_cart, "Account details" and the address form of the account pages). Each event records the user and the site it happened on. Nothing is recorded while WordPress is installed or while the personal data eraser runs: the eraser saves the customer, which must not send the customer to other accounts. The check is made by the admin AJAX action of the eraser; besides, the filter woocommerce\_privacy\_erase\_personal\_data\_customer (WooCommerce's customer eraser, fired after it saved the customer) records the user, and the sender of the request drops a recorded user for every account before it counts or sends anything. An eraser of another plugin that saves the user outside WooCommerce's customer eraser, and outside the admin AJAX request, is not recognized  
2. **The sender:** one function on the action shutdown (priority 30: after WooCommerce saves its session at 20 and the async runner of Action Scheduler at 10). For every recorded user it reads the customer as it is saved by then (WooCommerce fires profile\_update several times per save, before the billing fields are written) and sends POST [https://yespo.io/api/v1/contact](https://yespo.io/api/v1/contact) once per account (method send\_at\_request\_end() of the class Yespo\_Contact; the contact is rebuilt from the user when the call is retried). A user that was sent before and has no phone now gets its phone cleared after the update of the contact (POST https://yespo.io/api/v1/contacts by e-mail with contactFields sms, because the contact update does not clear a phone); the order matters: a bulk request by e-mail that reaches Yespo before the update of a contact whose e-mail changed creates an empty contact with the new e-mail. A contact that is sent for the first time needs no clearing. Fields that are empty are not changed in Yespo. One request sends at most 20 users; the others that have a valid mark are flagged (see ["Change not sent" flags](#change-not-sent-flags)), the others are left to the historical export. Changes made where the plugin is not loaded are not caught  
3. **Where a customer goes:**  
   * a user with a valid mark (see [Sent marks](#sent-marks)) on one or more sites: a profile change updates the contact in every account that has it (method get\_valid\_mark\_sites() of the class Yespo\_Marks), each account separately: a failure of one does not affect the others. A site that cannot send (see [Site state](#site-state)) gets the "change not sent" flag; a site without a key gets nothing  
   * a single site: any event of a user without a mark (a new user, a login, a profile change, also by an administrator) sends the contact to the one account and marks it  
   * a network, registration on the front of a site: the contact goes to that site and the user is marked there. A user created or added in the admin area, by WP-CLI, by the REST API (a user who may create users) or by the network sign-up is sent to the site that owns it: the selection of the historical export for one user (method is\_selected() of the class Yespo\_Export\_Users), so a member of one connected site goes to that site; a member of several without a trace waits for the first activity. The memberships are read at the end of the request, after WordPress has finished them. A user activated from the e-mail link (wp-activate.php) is recorded like any other new user; WordPress does not load the plugins that are active on a single site on that page, so the plugin sees the activation only when it is network-active, otherwise the user is sent at its first activity or by the historical export  
   * a network, first activity on a site of a user without a valid mark anywhere: the contact goes to that site and the user is marked there. A login on a site while the user has a mark on another one sends nothing; a profile change of such a user by an administrator is not a first activity and sends nothing  
4. **Sending:** 2xx and 409 (a repeated contact) count as sent and the user is marked. A temporary error (no response, timeout, 429, 5xx) sets the pause of the account and queues a retry job (see [Cron export tasks](#cron-export-tasks)); while the account is paused the change is queued at once without a request. 400 and other data errors are not retried and are written to the remote log. A send to the account of another site goes through the method run\_for\_site() of Yespo\_Site\_State: it switches to that site, checks that site's state, uses that site's API key, language (switch\_to\_locale() with the site's WPLANG, used for languageCode) and log tables, and switches back. Objects that send (Yespo\_Contact, Yespo\_Order) remember the site they were created on and refuse to send from another one. The retry job of such a send is stored on the site the request came from and carries the target site id  
5. **Waiting for Yespo, by the server:** where the server can end the response (PHP-FPM with fastcgi\_finish\_request(), LiteSpeed with litespeed\_finish\_request()) the response is ended first, right before the first request to Yespo (a request that sends nothing, for example a login of a customer that is already marked, does not end it), and the sends run after it with a 10 second timeout, so nobody waits. On a web request that cannot be ended early (Apache with mod\_php, CGI) the visitor waits for the end of the script: every request to Yespo has a 5 second timeout and the budget of 3 seconds is checked before each request, so no new request starts after 3 seconds from the first request of the sender (a request that started before that can still run up to 5 seconds); what does not fit gets the "change not sent" flag (a user with a valid mark, on a site that has a key) or is left to the historical export. The error entry that a refused request (for example a 400) adds to the log kept at Yespo is sent within the same time too: it takes only what is left of the 3 seconds and is not written when nothing is left. A contact that has to have its phone cleared takes two requests, the update first and the clearing second: if the update fails for a temporary reason the clearing is not sent and the retry job does both; if the clearing fails for a temporary reason, or the budget is used up between the two requests, the retry job repeats both (a flag would not clear the phone). While an account is paused after a temporary error nothing is sent to it and the change is queued at once, so during an outage the visitor waits for the failed request once per account: a save that concerns several accounts can wait for each account that was not tried yet, and a later save waits again for such an account. WP-CLI, cron and Action Scheduler requests have no visitor and use the 10 second timeout without a budget. The script goes on when the visitor leaves (ignore\_user\_abort)

#### User deletion

##### Soft delete

1. On a single site (not a network) the deletion is captured by the hook delete\_user. Before anything is removed, the orders of the user are flagged (see "Orders of a deleted user" below), and for a user that carries the mark of the current account of the site (see [Sent marks](#sent-marks)) a pending deletion is recorded: a row of the type contact\_delete with the user id as the external id in the table yespo\_pending\_deletes of the site (method record\_contact\_delete() of the class Yespo\_Pending\_Deletes). The row is recorded also when the site cannot send now (it is idle, for example after a rejected key, or Yespo is unavailable); a site without an API key, or whose account is held by another site, records nothing. No request is made during the deletion: the sender of the pending deletions (see [GDPR deletion](#gdpr-deletion)) sends DELETE [https://yespo.io/api/v1/contact?externalCustomerId={ID}\&erase=false](https://yespo.io/api/v1/contact?externalCustomerId={ID}&erase=false). The contact can be restored in Yespo  
2. In a network the hook delete\_user sends and flags nothing: it only means that the user is removed from one site (Remove on the Users screen, or WP-CLI wp user delete without --network), and the user stays in the network. Nor does remove\_user\_from\_blog send anything. The orders of such a user stay as they are and are still sent  
3. When a user is deleted from the network (Network Admin, or wp user delete --network; the hook wpmu\_delete\_user, which fires before anything is removed), a row of the type contact\_delete is recorded for every site where the customer has a valid contact mark (see [Sent marks](#sent-marks)), in the table yespo\_pending\_deletes of that site. The rows are written by SQL with the prefix of the target site, without switching to it (a table that is missing there is created), and also when the target site cannot send now (it is idle, deactivated or archived). A site without an API key, or whose account is held by another site, gets no row. Each site sends its own rows (its export cron, and for the current site also an Action Scheduler action), so the deletion in Network Admin does not wait for Yespo

##### Orders of a deleted user

An order of a user who was deleted or erased is never sent to Yespo again, so a later change of the order, the historical export or a "change not sent" flag cannot bring the customer back. This is done by a flag on the order, not by the email of the user.

1. **The flag:** the order meta yespo\_removed\_customer (value 1), written by SQL through the method upsert\_order\_meta() of the class Yespo\_Marks into both order storages (the same way as the sent marks, see [Sent marks](#sent-marks)); the order is not saved, so its modification time and hooks stay as they are. The class Yespo\_Order\_Guard finds the orders as the WooCommerce eraser does: by the id of the user or by the email of the account (any case), of every status, the trash included, and flags them before WooCommerce clears the customer of the orders. The orders of a site are flagged in one query per 1,000 orders
2. **When:** on a single site when the user is deleted (hook delete\_user), in a network when the user is deleted from the network (hook wpmu\_delete\_user: every site the user belongs to, archived, spam and deactivated sites included, in the order storage of that site, with or without a contact mark; when the request runs on a site without WooCommerce, for example Network Admin on a main site that has none, the orders of the other sites are found by SQL in their order storage, the same set of orders as the query of WooCommerce gives, and flagged without switching to the site), and when a personal data erasure of an existing user is done (the site of the request only). The flag is written whenever the plugin is active, whether or not the site has a key, is idle or lost its account. A failure of the order search (a database error) or of the flag write only goes to the [local log file](#local-log-file) (FLAG FAILED, without personal data) and stops neither the deletion of the user, nor the contact delete, nor the flags of the other sites of a network
3. **Effect:** the order builder (order\_bulk\_woo\_to\_yes() of the class Yespo\_Order\_Mapping) returns nothing for a flagged order, and for an order that WooCommerce anonymized (the order meta \_anonymized = yes), so every send path leaves it out as an order with nothing to send: nothing is marked, the "change not sent" flag of the order is cleared and nothing is written to the log. The selection of the historical export does not select such orders. Orders that were already sent stay in Yespo with the data they had; this is not an order deletion
4. **Known limits:**
   * An order with the email of the user that was placed as a guest is flagged only on the sites where the user is a member at the time of the deletion; on another site of the network such an order is not flagged
   * A user removed from one site only (not deleted from the network) is not flagged, and the user stays a customer there
   * A personal data erasure does not delete the account: the user stays, and a later profile change or a re-export of the contact sends the WordPress email of the user again. Only the orders stay blocked
   * Orders anonymized later by the WooCommerce retention settings are not sent (the meta \_anonymized), but orders already sent are not changed in Yespo
   * A site where WooCommerce or this plugin is not active when the user is deleted from the network gets no flags, and a network delete started on a site where this plugin is not active (or a user deleted while the plugin is inactive) flags nothing at all, so the earlier orders of that user may be sent later
   * The flag stays when the plugin is uninstalled (it holds no personal data)

##### GDPR deletion

1. The GDPR erasure request is captured by the hook wp\_privacy\_personal\_data\_erased of the site where the erasure is made. The function yespo\_clean\_user\_data\_after\_data\_erased\_function finds the user by the email (or login) of the request and records a row of the type contact\_erase in the table yespo\_pending\_deletes of that site (method record\_contact\_erase() of the class Yespo\_Pending\_Deletes), with or without a contact mark: the contact may have reached Yespo with an order. Only the account of that site gets DELETE [https://yespo.io/api/v1/contact?externalCustomerId={ID}\&erase=true](https://yespo.io/api/v1/contact?externalCustomerId={ID}&erase=true). The row is written also when the site cannot send now (it is idle, for example after a rejected key), and is sent when it can. A site without an API key, or whose account is held by another site, records no row. The orders of the user are flagged first (see [Orders of a deleted user](#orders-of-a-deleted-user)); a request for an email without a user flags and records nothing  
2. Contact deletes and erasures are sent by the sender of the pending deletions together with the order deletions, in one queue, the oldest first whatever the kind (see [Order deletion](#order-deletion), items 3 and 6, for when it runs, its lock and its limits). The user does not have to exist any more. A temporary error (no response, 429, 5xx) sets or lengthens the pause of the account (see [Pause and retries](#pause-and-retries)), stops the run and keeps the row; a 401 makes the site idle and keeps the row. Any other answer is final and removes the row, including 400 for an id that Yespo does not know and 404; no history row is written. A final answer that is not 2xx writes a line PENDING DELETE to the [local log file](#local-log-file), and a temporary error or such an answer one entry CUSTOM\_LOG\_DELETE\_YESPO\_CONTACTS\_ERROR to the [remote log](#remote-logging) (errorMessage "Error deleting contact {ID}: {code}" or "...: no response: {error}"; data with the domain, requestBody externalCustomerId and erase, responseBody and statusCode). There is no limit of attempts and no expiry, so a delete recorded while a site is deactivated or archived is sent after the site is reactivated or restored, as long as the plugin was loaded when the deletion happened. Pending rows of a site are dropped when a key of another account is saved there  
3. Yespo lets only about 12 erase=true requests in a row through, then answers 429 for over 20 minutes; that pauses the account of the site like any other temporary error, and the remaining rows are sent later  
4. A customer that was deleted or erased can come back with a later order or profile change: nothing prevents a contact from being created again. The orders that existed when the user was deleted or erased stay blocked (see [Orders of a deleted user](#orders-of-a-deleted-user)); a new order of the same email is sent

### Real-time orders data export

Orders are sent by the cron, not by a hook: the method schedule\_export\_orders() of the class Yespo\_Export\_Orders sends every order change once.

1. The site option yespo\_orders\_window\_since keeps the place the export has reached: the modification time (GMT) and the id of the last order handled, written as 2026-01-31 12:00:00|123. A new site, a reactivation of the plugin and every key save that starts the account over (the first key of the site, or a key of another account) start it 5 minutes back; older changes are sent by the "change not sent" flags and by the historical export  
2. Each minute the orders after that place are selected: shop orders (no refunds or checkout drafts) of the order storage in use that were modified at least 30 seconds ago, by wc\_orders.date\_updated\_gmt with the high-performance order storage and posts.post\_modified\_gmt otherwise, the oldest change first, the order id deciding between equal times. A guest order without a billing email and without a billing or shipping phone is not selected. At most 50 orders are sent per run. The run works until 40 seconds of the 60 second cron run have passed and starts no order that could end after that, so that the deletes that follow in the cron (see [GDPR deletion](#gdpr-deletion)) have time. An order is also not selected twice: the place moves after every order, so a change is sent once however long the cron was late, and a late cron run sends everything changed meanwhile (50 per run)  
3. For each order: the order is mapped using the method order\_woo\_to\_yes() of the class Yespo\_Order\_Mapping (the one order builder of the bulk export and the flags) and sent using create\_order\_on\_yespo() of the class Yespo\_Order via POST [https://yespo.io/api/v1/orders](https://yespo.io/api/v1/orders) with a timeout of 10 seconds  
4. A registered customer whose contact has no valid mark of the site (see [Sent marks](#sent-marks)), for example a customer of another site of the network who orders here for the first time, is sent first: POST [https://yespo.io/api/v1/contact](https://yespo.io/api/v1/contact), and the contact is marked after a 200. If the contact gets a temporary error, the order and the contact go to a retry job together (the job sends the contact, then the order). If Yespo rejects the contact with a data error, the order is sent all the same and the contact stays unmarked (a later change of the customer sends it again). A site without an API key sends nothing  
5. The answer: 2xx marks the order, except a 200 that lists the order in failedOrders: that is a data error, the order is not marked, its flag is cleared, it is written to the [local log file](#local-log-file) and it is not retried. 400 marks the order (as in 1.2.2). 401 puts the site idle: the run stops with the place left before that order, and a marked order is flagged. A temporary error sets the pause of the account and queues a retry job, which sends the order as it is when the job runs; the place moves past that order and the run stops (the orders after it are not queued one by one): while the pause lasts the next runs send nothing, and when the pause has ended but no request has succeeded yet, the first order is queued as a retry job that acts as the probe, and the run stops after it. A site that stops being able to send during the run stops it too, with the place left after the last order handled  
6. An order that has nothing to send (no customer, email or phone) is not sent and not marked, and its flag is cleared; it is sent when it is changed with the data added. An order of a deleted or erased user and an anonymized order are such orders for good (see [Orders of a deleted user](#orders-of-a-deleted-user)): the place moves past them  

A change made while the site cannot send (it is idle), or an order flagged after a 401, may be sent twice: once by the "change not sent" flag (see below) and once by this selection. Both send the order as it is when they run, so the second request carries the same current data and Yespo takes it as an update of the same order (externalOrderId)

The same can happen right after a new key (the first key of the site or a key of another account): an order changed in the last 5 minutes is sent by the historical export run and by this selection (the place starts 5 minutes back). Both send the current order, so Yespo gets an update of the same order  

The order modification time is kept up to date by the hook woocommerce\_update\_order. The orders table keeps wc\_orders.date\_updated\_gmt itself (it changes with every save). When the posts table is the authoritative storage (the high-performance order storage is not in use), WooCommerce changes post\_modified\_gmt only when the date or the status of the order changes, so the method update\_last\_modified\_time() of the class Yespo\_Order writes the current time to post\_modified\_gmt of the order; without it the change of an email or phone alone would not be sent.

### Order deletion

An order that was sent to Yespo is deleted in Yespo when it is deleted for good. Moving an order to the trash is not a deletion: the order is sent with the status CANCELLED, as any other status change, and can be restored.

The order is deleted in Yespo automatically shortly after it is permanently deleted, usually within a few minutes. If Yespo is temporarily unavailable or the API key stops working, the deletion is retried later. Orders deleted while the site is not connected or the plugin is inactive, or before the data update finishes, are not deleted in Yespo. If another plugin cancels the deletion of an order, the order may still be deleted in Yespo. A failed order deletion is logged to Yespo as CUSTOM\_LOG\_DELETE\_YESPO\_ORDERS\_ERROR, as in the Shopify integration.

1. **Capture:** the class Yespo\_Pending\_Deletes records the deletion in the hooks that fire before the order is gone, so that its mark can still be read: woocommerce\_before\_delete\_order (deletion by WooCommerce: the orders list and the order screen, bulk actions, Empty trash, the trash cleanup, the REST API, WP-CLI, other plugins; both order storages) and before\_delete\_post (a deletion by WordPress that bypasses WooCommerce: wp\_delete\_post(), wp post delete, the cleanup of the trash of the posts storage, and the backup post of the order that WooCommerce 8.2 to 8.7 deletes through the synchronization). Deleting a post that is only a placeholder of an order of the orders table (shop\_order\_placehold) deletes nothing in Yespo, because WooCommerce keeps the order; with the orders table as the authoritative storage a post counts only with the synchronization on and WooCommerce loaded. A refund is never sent, so its deletion records nothing. A deletion made while the plugin is inactive, or by a direct SQL query, is not captured. A deletion that both hooks report in one request is recorded once  
2. **What is recorded:** only an order that carries the mark of the current account of the site (see [Sent marks](#sent-marks)), and only when the site has an API key and its account is not held by another site of the network. The mark of version 1.2.2 (true) is not accepted. The row (type order, the order number as the id) is written to the table yespo\_pending\_deletes of the site the hook fired on (a table that is missing is created and the write repeated), also when the site cannot send now (it is idle, Yespo is unavailable or the plugin is not active on that site but a process of another site of the network deletes the order); a deletion that is recorded again only raises the revision of the row. The row stays until Yespo has answered it  
3. **Sending:** one sender serves every type of row (a handler per type of contact and order; the deletions of products go first, in one request per run, see [Product queue](#product-queue)) and is called by an Action Scheduler action of the hook yespo\_send\_pending\_deletes (group yespo), queued when a deletion is recorded and no action of the site waits, and by the export cron of the site (see [Cron export tasks](#cron-export-tasks)). The action is queued once per request, and again by an action itself while rows remain; it needs WooCommerce active on the site. Both ways take the lock of the sender, the site option yespo\_pending\_delete\_lock (the time it expires, 300 seconds, written with INSERT IGNORE; a stale lock is taken over), so a row is not sent twice. A site that does not send (see [Site state](#site-state)) or whose account is paused sends nothing and queues nothing, and the cron goes on when it can. A run that already works asks the database again before each request whether the plugin is still active on the site and the account is still its own: when not, nothing more is sent and the rows stay. A run sends at most 100 rows of contacts and orders together, the oldest first, and starts no request that could end after about 25 seconds from its start (or the end of the cron run); the sender needs no WooCommerce. The request is DELETE [https://yespo.io/api/v1/orders?externalOrderId={ID}](https://yespo.io/api/v1/orders?externalOrderId={ID}) with a 10 second timeout  
4. **The answer:** a 2xx, and any answer that is not temporary and not 401 (including 400 and 404), is final: the row is deleted, but only when its revision is still the one that was read, and, for an order, one row with the action delete and the status of the answer is written to yespo\_order\_log. Yespo answers 200 also for an order it does not know, and deletes asynchronously. A temporary error (no response, 429, 5xx) sets or lengthens the pause of the account (see [Pause and retries](#pause-and-retries)), keeps the row with the code of the answer and stops the run. A 401 makes the site idle and keeps the row until a key works. A row has no attempt limit and no expiry  
5. **Errors in the log:** a final answer that is not 2xx writes a line PENDING DELETE (the order and the answer) to the [local log file](#local-log-file). A temporary error or a final answer that is not 2xx also writes one entry CUSTOM\_LOG\_DELETE\_YESPO\_ORDERS\_ERROR to the [remote log](#remote-logging) (errorMessage "Error deleting order {ID}: {code}", or "Error deleting order {ID}: no response: {error}" when Yespo did not answer, for example "no response: cURL error 7: ..."; data with the domain, requestBody externalOrderId, responseBody and statusCode), instead of DATA\_SYNC\_FAILED; a 401 and a success write nothing. When the history row cannot be written (the id column of yespo\_order\_log is limited to 8,388,607 rows) or a pending row cannot be recorded, LOG INSERT FAILED with the table and the id is written to the local log file  
6. **Other events:** deactivating the plugin cancels the waiting action; the rows stay in the table and the cron sends them after the reactivation. Saving a key of another account drops the rows and the lock of the sender (see [Plugin authorization](#plugin-authorization)), so nothing goes to the new account. Deleting a site of a network drops the table with the other tables of the site. A copy of a site whose account is held by another site sends nothing and records nothing  

### "Change not sent" flags

A change of a customer or an order that could not be sent is remembered by a flag, so it is sent when the site can send again:

* Keys: the user meta {blog prefix}yespo\_change\_pending and the order meta yespo\_change\_pending (in the order storage in use). The value is the Unix time the item is to be tried at.
* A flag is set to now when a profile change or an order update arrives for an idle site (see [Site state](#site-state)), and when a contact send does not fit into the request (see [Real-time users data export](#real-time-users-data-export)); a site without an API key sets none. A flag is also set when the retries of an item run out or when its retry job is refused or dropped; in these cases an existing flag keeps its time.
* Flags are always sent in bulk, never one by one. Once a minute the export cron (method hand\_over() of the class Yespo\_Change\_Flags) sends the due flags, the oldest first: customers in one POST https://yespo.io/api/v1/contacts request (at most 500), then orders in one POST https://yespo.io/api/v1/orders request (at most 250), with a 30 second timeout each. The payload is built like the one of the single send. The batch is not an export: no export status row and no export queue table row is written. Nothing is sent while the site has no orgId or while the account is paused (see [Pause and retries](#pause-and-retries)).
* A flag whose item has no valid mark of the site (it was never sent, or was sent to another account) is dropped, because the historical export sends such items. Orders that still carry the mark of version 1.2.2 (the value true, also read from the post meta of the placeholder post when the orders table is in use) and no valid mark are left out of the selection and keep their flag until the mark is converted. A customer or order that no longer exists, or an order with nothing to send (an order of a deleted user and an anonymized order included, see [Orders of a deleted user](#orders-of-a-deleted-user)), loses its flag.
* Answer 200 deletes the flags of the sent items, but only if a flag still has the value read before the send, so a change made during the send keeps its flag; the items listed in failedContacts (matched by the echoed email, then phone, in the request order) or failedOrders (by externalOrderId) are a data error: their flag is deleted as well, without a mark, and a line with their ids is written to the local log (as the single send does), so they are not tried every hour. A 401 leaves the flags as they are (the site is idle until a key works). Any other answer except a temporary one (a 400 for the whole batch...) moves all flags of the batch one hour ahead. A temporary error (network error, timeout, 429, 5xx) leaves the flags as they are: it sets the pause of the account, which delays the next try. A customer that cannot be mapped now (no WooCommerce and a billing or shipping state) waits an hour.
* Reactivating the plugin sets the flags of the changes made while it was off, see [Data update after plugin reactivation](#data-update-after-plugin-reactivation). The pending retry jobs of a site are turned into flags when the plugin is deactivated there.

## Cron export tasks

The cron job yespo\_export\_data\_cron runs every minute and calls, in this order:

1. set\_orgId() of the class Yespo\_Account – if yespo\_orgId is absent or empty in yespo\_options, takes orgId from GET [https://yespo.io/api/v1/account/info](https://yespo.io/api/v1/account/info) and saves it (skipped when a key was saved meanwhile, see below); in a network the site then takes its account in the account registry, and when another site holds it the site is idle from this run on. orgId is used by remote logging and web tracking  
2. catch\_up() of the class Yespo\_Act\_Deact\_Export – only while a deactivation time is stored (see [Data update after plugin reactivation](#data-update-after-plugin-reactivation)): once the site has an orgId it flags the changes made while the plugin was off. Then hand\_over() of the class Yespo\_Change\_Flags – sends the due "change not sent" flags in bulk (see ["Change not sent" flags](#change-not-sent-flags))  
3. tick() of the class Yespo\_Export\_Run – the initial export: starts a run when one is due and continues the open run, the contacts and then the orders (see [Historical data export](#historical-data-export))  
4. schedule\_export\_orders() of the class Yespo\_Export\_Orders – real-time orders export  
5. send\_in\_cron() of the class Yespo\_Pending\_Deletes – sends the recorded deletions: contacts (see [GDPR deletion](#gdpr-deletion)), orders (see [Order deletion](#order-deletion)) and products (see [Product queue](#product-queue)), in the time that is left of the run  
6. check\_exist\_label\_500() of the classes Yespo\_Web\_Tracking\_Script and Yespo\_Web\_Push – if a script request returned 500, retries it every minute for 5 minutes, then shows the error form

A second callback of the same job runs after these (watch() of the class Yespo\_Products\_Queue): queued products without a waiting action get one, see [Product queue](#product-queue).

Step 3 also waits while the data of the site is migrated after a plugin update (see [Plugin update and data migration](#plugin-update-and-data-migration)) and while the account of the site is paused (see below); step 4 sends no orders while the account is paused (its place stays); step 2 waits for the pause only for the flags (they are sent only when the account is not paused); steps 1 and 6 do not wait, step 5 waits for the pause; a site that does not send (see [Site state](#site-state)) skips the whole task.

### Pause and retries

A temporary error is no response (network error, timeout), 429 or any 5xx. Any request to Yespo for contacts, orders or products that ends so sets or lengthens the pause of the account of the site (site option yespo\_send\_pause: until timestamp and step). The pause grows with every such failure: 1, 3, 5, 10 and 15 minutes, then stays at 15 minutes. With 429 the pause is at least Retry-After (at most 1 hour; a longer value is cut and logged). The first answer that is not a temporary error (including 400 and 409; a 401 neither sets nor removes it) removes the pause.

* While the pause lasts, the historical export waits (the batches send nothing) and the runtime sends are queued instead of sent. An export stopped by a temporary error resumes after the pause  
* A retry is an Action Scheduler job: hook yespo\_send\_retry, group yespo, arguments: the site id of the account, the type (contact or order) and the user or order id. It is listed in WooCommerce → Status → Scheduled Actions of the site that started the send. The attempt number is kept in a site option yespo\_send\_attempt\_{hash}, not in the arguments, so a pending job of the same item is not duplicated. The payload is built from the current data when the job runs  
* The job runs when the pause ends: retries after 1, 3, 5, 10, 15 and 15 minutes (the delay is the current step of the account). When the pause is not over the job moves itself without a request; only the first job after the pause sends (one probe per account) and the others wait for the new pause end if it fails  
* A retry job and a runtime send use a 10 second timeout (a runtime contact send on a web request that cannot be ended early uses 5 seconds, see [Real-time users data export](#real-time-users-data-export))  
* A retry job keeps the orgId of the account it was scheduled for (in the option yespo\_send\_attempt\_{hash}). When a key of another account is saved (or the site takes over an account, see [Plugin authorization](#plugin-authorization)), the pause is removed and the pending jobs of the site are cancelled: a job aimed at this site with its attempt option, a job aimed at another site of the network with a "change not sent" flag at that site. A job that still runs later for a site whose orgId changed, also one stored on another site of the network, ends without a request and without a flag. A job that runs on a site whose account is held by another site (a copy of a site that carries the jobs of its source, or a job the copy queued itself for another site) sends nothing from that site and is dropped (RETRY DROPPED); when it is aimed at another site and is not stale, its item gets a "change not sent" flag at that site, so that site sends it (for a copied job of the source an extra send of an item it already sent, which Yespo accepts). A job scheduled by an earlier version has no orgId and runs as before  
* After the 6th failed retry the item is given up and RETRIES EXHAUSTED is written to the [local log file](#local-log-file); the pause stays until a success. RETRIES EXHAUSTED is also written when no job can be queued: Action Scheduler is not available or not started, WooCommerce is not loaded, or the job could not be scheduled. Retries need Action Scheduler 3.5.5 or newer (bundled with WooCommerce), started (the action action\_scheduler\_init has run); with an older one no retry job is queued  
* Data errors (400, failedContacts, failedOrders) are not retried; 401 is not retried either: the site is put idle and the item gets a "change not sent" flag when it has a valid mark. 409 on POST contact counts as sent  
* The table yespo\_errors is no longer written or read (it stays until the plugin is deleted); the pause replaces it  

## Data update after plugin reactivation

Changes made while the plugin was deactivated are not sent during the activation: the activation only sets "change not sent" flags (see ["Change not sent" flags](#change-not-sent-flags)), which the export cron sends in bulk (class Yespo\_Act\_Deact\_Export):

1. On deactivation of a site that has an API key, the time is saved to yespo\_options: yespo\_plugin\_deactivated\_unix and yespo\_plugin\_deactivated\_datetime (a time that is still stored from an earlier deactivation is kept). A site without a key stores nothing, and its yespo\_options is not created. The cron jobs are cleared. The pending retry jobs of the site (Action Scheduler, hook yespo\_send\_retry; only on a site with WooCommerce) are cancelled and their customers and orders get a flag on the sites they were meant for. The waiting Action Scheduler action of the pending deletions (hook yespo\_send\_pending\_deletes) is cancelled too; the recorded deletions stay in the table and the cron sends them after the reactivation. The waiting actions of the product sync (group yespo-products) are cancelled, the queued products stay; with the product sync on, the activation queues them and the whole catalog (see [Product queue](#product-queue))  
2. On activation the site is registered as the holder of its account in a network (see [Multisite: one account per site](#multisite-one-account-per-site)); when another site holds the account nothing is flagged and the stored time is removed. Otherwise, when the site has an API key and an orgId, in a few SQL queries (no WordPress or WooCommerce objects, no Yespo request):  
   * Contacts already sent to Yespo (with a valid mark yespo\_contact of the site, see [Sent marks](#sent-marks)) whose last\_update meta is not before the deactivation time get the flag {blog prefix}yespo\_change\_pending = now (an existing flag is overwritten)  
   * Orders of the site (shop orders only: no refunds, no drafts, no child orders) with a valid mark sent\_order\_to\_yespo, or the mark true of version 1.2.2 (with the orders table in use, version 1.2.2 wrote it to the post meta of the placeholder post of the order, so that place is read too), whose modification date in the order storage in use (wc\_orders.date\_updated\_gmt or posts.post\_modified\_gmt) is after the deactivation time get the order flag yespo\_change\_pending = now, also in the other order storage where the order has a row there  
   * Both keys are removed from yespo\_options. Without a limit on the number of items, nothing is lost when the account is paused or Yespo is unavailable: the flags wait  
3. A site that has a key but no orgId yet (an installation of version 1.2.2) keeps the stored time: the export cron flags the changes after it has saved the orgId. If the site is idle by then the cron run ends and nothing is flagged. The stored time is removed only when the account is held by another site; for any other idle reason it is kept and the changes are flagged once the site can send again  
4. Users and orders created while the plugin was off have no mark and are left to the historical export: the activation of a site with an API key sets yespo\_reexport\_pending, so the next run of the export sends them  

## Plugin update and data migration

The class Yespo\_Migration brings the data of a site from version 1.2.2 to the current layout. It does not depend on the WordPress upgrader, so it also works for a plugin updated by copying files and for a site nobody opens in the admin:

* **Steps:** every change of the data layout is a step of the registry Yespo\_Migration::STEPS. The key of a step is a version of up to four parts, the steps run in the order of the keys, and the key of the last finished step is stored in the site option yespo\_db\_version (the constant Yespo\_Migration::DATA\_VERSION is the key of the last step of the registry). A step declares its kind (ddl: one idempotent change that runs at once; data: Action Scheduler batches with a cursor, or, when the work is bounded, at once), whether the export waits while it is pending and whether it triggers the re-export. The steps:  
  * 1.3.1 – the migration of the layout of version 1.2.2, described below (quick steps, order steps, re-export, the network step). It is the only step that makes the export wait and that triggers the re-export  
  * 1.4.0.1 (ddl) – the table yespo\_removed\_users of version 1.2.2 is dropped (DROP TABLE IF EXISTS): nothing reads or writes it any more, and it keeps the emails of deleted users in clear text  
  * 1.4.0.2 (ddl) – the table yespo\_products\_sync is created (dbDelta)  
  * 1.4.0.3 (ddl) – the table yespo\_products\_queue is created (dbDelta)  
  * 1.4.0.4 (data, at once) – the contact deletes and erasures that wait in yespo\_contact\_log (action delete or erase, status 0) move to yespo\_pending\_deletes, one row per user and type with the time of the first of them (a row that is pending already stays), and are removed from the log; both statements run in one transaction. A site without the log table has nothing to move. Nothing is paused and nothing is exported again  
* **When:** the data version of the site is compared with the registry on every load of the site (front, admin, AJAX, cron; hook init, priority 5, after Action Scheduler started) and when the plugin is activated; the steps above the stored key run, the steps at or below it are skipped (also a stored version above the registry: nothing runs). An ordinary update does not migrate again. A site of version 1.2.2 has no yespo\_db\_version and runs every step; a new site gets the last key at once; a site of version 1.3.1 runs only the steps after 1.3.1, without a pause of the export, without a re-export and without the network step  
* **A step that runs at once and fails** (a database error or an exception) keeps the version, writes one line to the [local log file](#local-log-file) (property MIGRATION) and waits before the next attempt: 1, 5, 15 and then 60 minutes. The time of the next attempt is kept in the site option yespo\_migration\_state (failed\_step, failed\_attempts, retry\_at), so a page view does not ask the database again before it; the lock is released, nothing is paused and nothing fatal happens. When the step succeeds the failure is forgotten  
* **Quick steps** (at once, under a lock): the missing plugin tables are created (a network-activated installation, a site created after the update); the capabilities that 1.2.2 added to the roles (create\_plugins and the demo ones, such as edit\_demoes) are removed from every role; the columns of 1.2.2 (contact\_id, yespo\_id) are dropped; on a single site the user meta yespo\_bad\_request and user\_auth\_label are deleted  
* **Order steps** (Action Scheduler jobs of the hook yespo\_migration\_batch, group yespo, in batches of 1000 orders; the filter yespo\_migration\_batch\_size changes the size). The progress is kept in the site option yespo\_migration\_state. A batch that fails (an error or an exception, retried after 5 minutes) is counted; 5 failed batches in a row give the phase up, a successful batch resets the count. A site without WooCommerce or Action Scheduler, or with no order meta to convert, is migrated at once. On a site updated from version 1.2.2 while WooCommerce is off the order marks are not converted, so its orders are sent once more by a later daily export. The phases:  
  1. With the orders table in use: the marks sent\_order\_to\_yespo and yespo\_bad\_request that 1.2.2 wrote to the post meta of the placeholder posts are copied to wc\_orders\_meta (a row that exists there stays); the post meta rows stay, so that a later switch back to the posts storage finds the marks  
  2. The marks true become the orgId of the site, with the orgId of the site read when the migration starts (when the site has none yet, when the conversion starts); while the site has a key but its orgId is empty, the conversion waits until the cron has saved it and no mark is deleted. An order whose meta yespo\_bad\_request says Yespo rejected it is not converted: its mark and its "change not sent" flag are deleted, so the export sends it once. The orgId is read from the database before every batch; when the orgId of the site changed (a key of another account was saved) or is gone together with the key (the settings were removed), the remaining marks true and their flags are deleted instead. The new value is written to the other order storage too, where the order has a row (the existing mark row is changed, a missing one is added, a value that is there stays), so no mark true is left in either storage. Converted orders keep their flags, which become valid  
  3. The order meta yespo\_bad\_request is deleted from both storages  
* **An exception in the version check of a page load** (the start or the resume of the step 1.3.1 with the network step, the locks, the storing of the versions; an exception inside a step that runs at once is the failure of the step, above) is caught: the request returns to the site it started on (Multisite), the exception is written to the [local log file](#local-log-file) (property MIGRATION) and the load goes on. The step stays unfinished, so the steps after it do not run and, for the step 1.3.1, the export waits. When the step has no stored progress, the attempt is also recorded (a second line) and the next one waits 1, 5, 15 and then 60 minutes (the same yespo\_migration\_state fields as for a step that runs at once); once the progress of the step 1.3.1 is stored, every load tries to resume it, without a pause. An attempt that cannot be recorded is tried again on every load. An exception after the version of the step was stored only writes the line
* **While the step 1.3.1 of a site is pending** only the export waits: the cron does not start or continue the initial export, and the admin actions that start or resume an export answer with the reason migrating. Runtime sends, "change not sent" flags, the real-time orders window and GDPR deletion go on as usual  
* **Re-export:** when the step 1.3.1 of a site that has a key ends, the site option yespo\_reexport\_pending is stored (the time). It is only a marker: the export that starts from it (contacts, then orders, because the contact marks of 1.2.2 are not converted) is not part of this migration. The migration does not leave the start to the next cron run: it queues one more action of the hook yespo\_migration\_batch, and when that action runs (the same queue run, or the next one) a site that has a key and can send makes one step of the export (the cron's step, class Yespo\_Export\_Run, method tick()). The action is queued by the request that finished the migration and runs in the Action Scheduler queue, never in the page request  
* **Multisite, network step** (a part of the step 1.3.1): before the first site migrates, the network step runs once, marked by the network option yespo\_network\_version, which holds 1.3.1 and not the key of the last step. A request that runs it holds a lock kept in an option of the main site (yespo\_network\_migration\_lock) and handles a portion of the sites: at most 100 (the filter yespo\_network\_step\_sites changes the number) and for at most 15 seconds, the site it is on being finished. The progress (the last site id handled, the sites for the notice so far) is kept in the network option yespo\_network\_step\_progress; while sites are left, the sites wait (the export of a site waits for the network version, as for its own migration) and the next load of any site goes on from the stored site id. A request that is killed holds the lock for 10 minutes, then the step resumes from the stored point. The network version is stored by the request that handles the last site, and the progress is removed. The step deletes the user meta yespo\_bad\_request and user\_auth\_label of the network (once, in the first portion), registers the account of every site that has the plugin active and an orgId in the account registry in ascending site id (of two sites on one account the lower id keeps it, see [Multisite: one account per site](#multisite-one-account-per-site)) and stores the sites that have WooCommerce and a key in the network option yespo\_network\_active\_sites (written when the last portion is done). The step is started by the first site that loads, so it does not depend on the main site  
* **Network Admin notice:** while the plugin is network-activated (an installation made with version 1.2.2), a notice in the Network Admin lists the stored sites and asks the super admin to network-deactivate the plugin and activate it on each of them (every site needs its own activation, and the changes made while the plugin is off are sent after the activation, see [Data update after plugin reactivation](#data-update-after-plugin-reactivation)). Nothing is switched automatically  
* A lock is an option that holds the time it expires (10 minutes): yespo\_migration\_lock of the site keeps two requests from migrating the same site (the steps that run at once run under it as well). A request that does not get a lock leaves the work to the one that has it; the next load of the site continues when a batch is lost  
* The version of the plugin (YESPO\_VERSION and the Version header of yespo.php) is also used as the version of the scripts and styles  

## Product sync state

The product sync is off for every connection, a new one and an existing one after a plugin update: nothing is sent to the Products API until an administrator turns it on. The classes live in integrations/products/ (namespace Yespo\\Integrations\\Products); they do nothing on load (the hooks of the [product queue](#product-queue) are added in functions/functions.php, those of product changes by Yespo\_Product\_Hooks::register(), called there).

* **Option yespo\_product\_sync** (per site, autoload off), class Yespo\_Product\_Sync\_State: enabled, ever\_enabled (it was on once; used by the notice "the sync is off" and by the account\_changed flag of the [status](#product-sync)), org\_id (the account the state belongs to), locked\_org\_id (the account the brand source was locked for after the first Enable; a lock stays when the account changes), run (idle, in\_progress, complete, error), run\_id, total (the estimate at the start of a pass), error\_code (only for an error the administrator can retry), cursor (where the pass goes on), last\_updated\_date (the newest updatedDate given to a request, Unix time; kept when the account changes), catalog\_language (the pinned languageCode of the catalog, empty = not pinned; cleared when the account changes, see [Product mapping and catalog rules](#product-mapping-and-catalog-rules)), brand\_source and brand\_attribute (see [Brand source](#brand-source); kept when the account changes). Synchronized and failed are not stored: they are counted from the table. Reading the option when it does not exist answers the defaults (off, idle) and writes nothing  
* **Counters:** while a pass is in progress or stopped with an error, the products of the pass counted by run\_id (a batch sent twice counts once) and a total that is at least what is counted; otherwise the table as it is now: accepted rows, failed rows, all rows  
* **Account change:** the state belongs to one account. When the orgId of the site is another one than the state's, the next read resets the state; the same reset runs when a key of another account is saved and when the site takes over an account of another site (Yespo\_Account::reset\_run\_state(), method reset\_for\_account()): the rows of the table, the queued products with the kept batch size and the pending actions of the group yespo-products are removed, the sync is off and idle, the state is bound to the new account, the brand source, its lock and ever\_enabled stay. Nothing is sent to the new account until the administrator turns the sync on. A key of the same account changes nothing  
* **A request on its way when the state is reset** writes its result only while its run\_id and org\_id are still the state's (update\_if\_current(); a result that does not match is dropped)  
* **Table:** the repository Yespo\_Products\_Sync\_Table writes rows (a pending row before the request; accepted with the hash; failed without a hash), reads them by id, by parent and by status, walks all ids in pages and counts them. It is created by the activation and by the step 1.4.0.2, and created again by a write that finds it missing  
* Multisite: the table and the option are per site; deleting a site drops its table, the uninstallation drops the tables of every site. The uninstallation also removes the option yespo\_product\_sync, with the brand source and its lock  

## Product Sync

**Purpose.** Sends the whole catalog of the shop to Yespo once the administrator turns the product sync on, and keeps it current afterwards (see [Product queue](#product-queue)).

**Implementation.** Class Yespo\_Products\_Pass (integrations/products/) starts and stops the *pass* over the catalog; the runner of the [product queue](#product-queue) sends it, with the same lock, limit of requests per minute, send pause and batch size. A portion of the pass and a portion of the changed products are taken by turns while both have something, so neither holds the other back.

**Enabling.** AJAX actions, all of them for administrators only (manage\_options), each with its own nonce in the field {action}\_nonce (in yespoVars: yespoProductSyncEnableNonce, yespoProductSyncDisableNonce, yespoProductSyncRetryNonce, yespoProductSyncStatusNonce). Enable and retry answer an error with the status no\_woocommerce without WooCommerce, and the reason of it on an idle site (see [Site state](#site-state)). Disable and status send no product and work also then.

| Action | What it does |
| :---- | :---- |
| yespo\_product\_sync\_enable | turns the sync on, locks the [brand source](#brand-source), pins catalog\_language and starts one pass; nothing while the sync is on already (also for two requests at once). A site whose account has no orgId yet asks for it first, and answers no\_account when it cannot |
| yespo\_product\_sync\_disable | turns the sync off: no further batch is started, the request on its way finishes and its result is stored. Nothing is deleted in Yespo and the rows of yespo\_products\_sync stay; the queued changes and the waiting actions are removed. Pending product deletions are not sent while the sync is off |
| yespo\_product\_sync\_retry | goes on with a pass that stopped with an error |
| yespo\_product\_sync\_status | changes nothing |

Each answers the status: enabled, ever\_enabled, run, error\_code, message (the text of a stopped pass), idle\_reason (empty when the site can send), connected (the site has a key), account\_changed (the sync was on before and is off because the account changed or was taken over, on a site that can send), summary (the line under the counters, the number is the synchronized one), brand (the [data of the brand source](#brand-source) with the label of the source in force, also of one that is gone), total, synchronized, failed, counter\_texts (the last three formatted for the page).

**Section of the plugin page.** The view backend/views/product-sync.php, printed by settings.php under the area that plugin-admin.js draws, only while WooCommerce is active. It is hidden while the site has no key, and a key save shows it without a reload. The state of the page load and the texts that depend on it come in yespoVars.productSync (null without WooCommerce) and are drawn by the class YespoProductSync; loading the page sends no request for it.

* Enabled / Disabled with the button Enable / Disable; Disable asks for a confirmation in a dialog. The counters, the summary and In progress / Complete are shown only while the sync is on; a stopped pass shows its message with *Contact Support* and *Try again*
* On an idle site the error and the progress status are hidden, Enable is disabled and Disable works; a rejected key (unauthorized) also puts an error icon and "Invalid API key." at the title
* The [brand source](#brand-source) is a form until it is locked: the first Enable saves the shown selection and then enables, and a save that fails stops it. A stored source that is gone leaves the choice empty, and Enable waits for one. Once locked only the value is shown. A warning is shown while the source in force is unavailable
* A hint says that the account changed while account\_changed is true
* **Requests:** POST, every answer is read as JSON whatever its HTTP code and judged by success. The status is asked every 5 seconds, one request after another, only while the sync is on, the pass is in progress and the site is not idle; it is also asked once after a key save, when the key check of the page disagrees with idle\_reason and when the progress of the [Contacts and Orders sections](#contacts-and-orders-sections) reports a rejected key that this section does not show. A request without an answer, with a server error or with an unreadable answer is repeated after 5 seconds, another refusal stops the polling with its message. An answer older than the last action of the administrator is dropped. The first status that reports a rejected key also updates the [status line](#admin-notices-and-status-line)
* The function yespoRenderSyncBlock() and the CSS classes yespoSync\* draw the title, state, counters and error of a synchronization block; the [Contacts and Orders sections](#contacts-and-orders-sections) use them too

**Historical sync** (the pass). Every enabling starts one from zero counters.

1. Total at the start is an SQL estimate: published products without the variable and grouped ones, and published variations of published products. It is shown as at least synchronized + failed; once the pass is complete the counters are those of the table.
2. Published products and variations are read in ascending order of their ids after the *cursor* kept in the option yespo\_product\_sync, a portion of the batch size at a time, and each is handled as a changed product of the queue: sent, skipped when Yespo already accepted the same data, handled by the action of its reason when it left the catalog. The cursor moves past a request once it is answered. A product published or created behind the cursor is sent by the hooks.
3. Only after the catalog was walked to its end: the rows of yespo\_products\_sync the pass did not see (another run\_id) are decided from the product as it is now - a product that left the catalog gets the action of its reason (out of stock by default), one that does not exist any more is deleted through the pending deletions.
4. The run is complete, also when some products were rejected.

The run goes on in the background: the minute cron queues its action again after an idle site got a working key, after a run that died, or when WooCommerce is active again. Deactivating the plugin keeps the cursor: the next activation goes on from it, and queues only the part of the catalog the pass was already past.

**Sync failures.** A request of the pass answered 400, 403 or without readable results (also any other final error) stops the pass: run error, error\_code, the remote log event PRODUCT\_SYNC\_FAILED. Its products stay before the cursor; *Try again* reads them from the shop anew, the counters stay. Changed products are still sent meanwhile, and a batch of them rejected as a whole is marked failed. Temporary errors, 413 and 401 are handled as for the queue: the run waits and stays in progress. A product that cannot be read, or whose data cannot be encoded as JSON (NAN or INF from a filter), is marked failed with a line PRODUCT NOT SENT in the [local log file](#local-log-file); the other products are sent.

**Nightly pass.** Class Yespo\_Products\_Night\_Pass: once a day it goes through the whole catalog again, in the background, for what the hooks do not catch (products written by SQL or by imports that skip them, changed shop settings) and for rejected products.

* **Action:** hook yespo\_products\_nightly\_pass, group yespo-products, one per site, a daily cron action of Action Scheduler at a minute between 01:00 and 05:00 of the site's time zone that depends on the site's address (the sites of a network do not start together). It is added when the sync is turned on and on activation; the minute cron adds it when it is missing. Disabling, another account and deactivation remove it.
* **Start:** nothing while the sync is off, the site is idle or without WooCommerce, or a pass of the administrator is in progress or stopped with an error. While the previous nightly pass is not finished no second one starts; its runner is queued again.
* **Pass:** as the historical sync above (catalog, then the rows it did not see), by the same runner, with the same limit of requests and send pause, by turns with the changed products. It has its own night\_run\_id and night\_cursor in the option yespo\_product\_sync, so the section, its status and its counters do not change (the counters are those of the table) and no PRODUCT\_SYNC event is written. It sends products without a row, changed ones (hash), rows left pending and rejected ones; unchanged products are not sent. A request rejected as a whole marks its products failed and the pass goes on; temporary errors, 413 and 401 are handled as in the visible pass.
* **Rejected products:** the column retries counts the nightly re-sends that were rejected again. At 3 the nightly pass leaves the row alone. A changed product (the hooks) and the visible pass send every failed row whatever its retries and set the count to 0. A product that no longer exists, or whose action is delete, is deleted whatever its retries.

**Logging.** Remote log events PRODUCT\_SYNC\_ENABLED, PRODUCT\_SYNC\_DISABLED (not on an idle site), PRODUCT\_SYNC\_FAILED, and one SEND\_PRODUCTS\_BULK\_\* or DELETE\_PRODUCTS\_BULK\_\* event per request of the Products API (see [Remote logging](#remote-logging)).

**Account change.** A request is made only with a key read together with its orgId and only when that is the account of the sync, so the products of one account are never sent with the key of another. A reset of the state while a batch is on its way leaves nothing in yespo\_products\_sync. A running process also reads from the database, right before a request, whether another site has taken the account over or the plugin was deactivated on the site: the request in flight finishes, nothing more is sent.

## Products API client

**Purpose.** Sends products to the Yespo catalog of the account of the current site and deletes them there: POST and DELETE https://yespo.io/api/v1/products. The client registers no hook; the plugin calls it from the [product queue](#product-queue) and from the sender of the pending deletions.

**Implementation.** Classes in integrations/products/:

* **Yespo\_Products\_Api**: send($products, $language) and delete($items). The request body of send() is {"languageCode": …, "products": […]} (no siteId), of delete() {"products": [{"productId": …, "updatedDate": …}]} with updatedDate in RFC 3339, UTC. The products are sent as the caller built them. One call is at most one request through Yespo\_Api\_Client with a 20 second timeout; it never sleeps and never repeats. The request bodies are written to no log table and no remote log; the remote log entry of a request (counters, ids and the answer) is written by the callers, see [Remote logging](#remote-logging)
* **Yespo\_Products\_Result**: the status of the request, the HTTP code, headers and body, retry\_after (seconds from the Retry-After header, null without one), and items: per productId the status accepted or rejected with code and message
* **Yespo\_Products\_Batcher**: split() cuts a list into batches of at most 500 products and 10 MB of JSON, in order; a product larger than a whole request goes alone. The filter yespo\_products\_batch\_size changes the number (1 to 1000, default 500). get\_next\_size() gives the size of the next batch: half of the sent one (down to 1) after a 413 or after the third temporary failure in a row (timeout, 5xx, network error) of the same batch, the default after a success. The size and the count of failures are kept by the caller
* **Yespo\_Products\_Limiter**: at most 60 requests in any 60 seconds per site, POST and DELETE together. The times of the last requests are kept in the site option yespo\_products\_rate\_window (autoload off) and a slot is taken by compare-and-set, so parallel processes do not take the same one. get\_wait() answers how many seconds are left until a slot is free. The uninstallation removes the option

**Request status.**

| Status | When | What it means for the products |
| :---- | :---- | :---- |
| ok | 2xx, every sent product accepted | done |
| partial | 2xx, at least one product rejected | see items. A sent product that the answer does not name is rejected with the code missing\_in\_response |
| bad\_request | 400, a 2xx answer without readable items, any other status not listed here | not to be sent again as it is |
| too\_large | 413 | send again in smaller batches; a single product is rejected with the code too\_large |
| forbidden | 403 | not to be sent again as it is; the site is not idle |
| unauthorized | 401 | the key is rejected, the site is idle from now on (see [Site state](#site-state)) |
| rate\_limited | 429 | temporary, send again after the pause |
| server\_error | 5xx | temporary, send again after the pause |
| network | no response (network error, timeout) | temporary, send again after the pause |
| wait | the 60 requests per minute are used up; nothing was sent | try again after wait seconds |
| refused | the list is empty (reason empty) or the site is idle (reason = the idle reason); nothing was sent | — |

**Sync failures.** The client calls after\_request() of Yespo\_Send\_Queue without the remote log (the callers write the entry of the request): a temporary error sets or lengthens the send pause of the account, which contacts and orders share (see [Pause and retries](#pause-and-retries)), any other answer removes it, and a 401 makes the site idle. The client does not check the pause itself: the caller does not send while it lasts.

**API methods.** POST /api/v1/products (create and update, chosen by the action field of each product), DELETE /api/v1/products (the id of a product Yespo does not have is accepted too). The answer holds summary (received, accepted, rejected) and items (productId, status, code, message; an object for one product, a list for several, in any order). An accepted item means that the request passed the check, not that the values are right: Yespo does not reject a value of a wrong type in price, so the payload has to be typed correctly by the plugin.

## Product mapping and catalog rules

**Purpose.** Decides whether a WooCommerce product belongs to the Yespo catalog and builds its payload for POST /api/v1/products. It registers no hook and sends nothing by itself; the [product queue](#product-queue) calls it.

**Catalog selection** (Yespo\_Product\_Eligibility::check()). In the catalog: published, without a password, catalog visibility other than Hidden, with a price. External products follow the same rules as simple ones. Variable product: only its enabled variations with a price, and only while the parent is published, has no password and is not hidden; the parent itself is not sent. Grouped products are not sent (their children are products of their own). Out of stock products are in the catalog (isInStock 0); the WooCommerce setting "Hide out of stock items" and the visibilities "Shop only" / "Search only" do not matter. A product type added by another plugin has to be purchasable as well.

check() returns eligible or the reason: trash, draft, pending, private, future, password, hidden, no\_price, variation\_disabled, parent\_unavailable, product\_type (variable or grouped, or a variation whose parent is gone or has a type without variations now), not\_purchasable, filtered.

The filter **yespo\_product\_is\_eligible** (bool $eligible, WC\_Product $product) has the last word, in both directions:

```php
add_filter( 'yespo_product_is_eligible', function ( $eligible, $product ) {
	return 'gift-card' === $product->get_sku() ? false : $eligible;
}, 10, 2 );
```

**Removal and re-sending.** What the reason does is one map, the constant Yespo\_Product\_Eligibility::UNAVAILABLE\_ACTIONS (reason => action); changing a default is changing its line. It applies only to a product or variation that was sent (it has a row in yespo\_products\_sync); one that was never sent causes no request.

| Action | What happens | Reasons by default |
| :---- | :---- | :---- |
| out\_of\_stock | an update with productId, updatedDate and isInStock 0; Yespo keeps the rest, the row stays | trash, draft, pending, private, future, password, hidden, no\_price, variation\_disabled, parent\_unavailable, not\_purchasable, filtered |
| delete | DELETE through the pending deletions; the row is removed | product\_type |
| keep | no request; Yespo and the row stay as they are | none |

A product or variation that does not exist any more (deleted for good, trash emptied) is always deleted: it is not a matter of the map or the filter.

The filter **yespo\_product\_unavailable\_action** (string $action, string $reason, WC\_Product $product) changes the action of one product; a value other than out\_of\_stock, delete or keep counts as the default:

```php
add_filter( 'yespo_product_unavailable_action', function ( $action, $reason, $product ) {
	return 'draft' === $reason ? 'delete' : $action;
}, 10, 3 );
```

A product that comes back (restored from the trash, published, Hidden or password removed, price added, variation enabled, no longer excluded by a filter) is sent again with its current data and the real isInStock. Being out of stock does not remove a product: only isInStock changes. A change of a filter or of the map is not a change of a product: the next save of the product or the nightly pass applies it.

**Change of the product type.** A variable product turned into a simple, external or grouped one, or back: the ids that are not products any more are deleted, whatever the status of their rows, and the new ones are created. WooCommerce deletes the variations when a product stops being variable; variations that stay (the filter woocommerce\_delete\_variations\_on\_product\_type\_change) are deleted in Yespo all the same. A product that became variable or grouped is deleted by its own id, its variations (or children) are sent. When the runner takes a product, it also queues the variations that were sent for it and are not its variations now. A type that is missing only because its plugin is turned off is not a change of the type.

**Field Mapping** (Yespo\_Product\_Mapper::map()). A field without a value is left out; null is never sent.

| Field | Source |
| :---- | :---- |
| productId | id of the product or variation |
| itemGroupId | id of the parent; variations only |
| action | update when the row of the product holds the hash of an accepted send, otherwise create |
| updatedDate | time of the send, RFC 3339, UTC; one value for all products of a mapper, always later than the one given before (Yespo ignores an update with an older date) |
| name | product name; for a variation the name WooCommerce builds |
| imageUrl | image of the variation, otherwise of the parent, otherwise the WooCommerce placeholder |
| url | permalink |
| isInStock | 1 or 0; on backorder is 1 |
| price | price as a visitor sees it (with or without tax by the shop settings, scheduled sales included); the customer of the current request is not taken into account |
| oldPrice | regular price, the same way; only when it is higher than price |
| currency | store currency |
| categories | product categories (of the parent for a variation): id, name, path (from the root to the category), type "category"; {name: "Uncategorized", type: "category"} without categories |
| brand | brand from the chosen source, at most 256 characters, see [Brand source](#brand-source) |
| description | description of the variation, otherwise of the parent, as plain text, at most 10000 characters. Yespo rejects a product whose description holds a tag, so a tag written as text (&amp;lt;name&amp;gt;) is cut out too; a single <, >, <= and & stay |
| tags | visible attributes, {"Color": ["Black"]}; for a variation its own values ("Any …" has none) and the visible attributes of the parent that are not used for variations. The key is the label of the attribute as it is: of a global attribute the label the shop shows (wc\_attribute\_label()), of a custom one its name, as plain text (HTML entities decoded, ends trimmed), with no transliteration and no replaced characters. Yespo rejects the whole product for a key with anything but Latin letters, digits, "\_", "." and "-", so an attribute with such a label ("Колір", "Screen size") is not sent in tags; the product is. Attributes with the same key are one tag |
| translations | [{language: {name, url, description, categories}}] from the translation provider; none by default |
| remove | fields: oldPrice and description when the product has none (brand too while a brand source is in use, see [Brand source](#brand-source)); tags: keys of the last accepted send that are gone (compared exactly: Yespo tells keys apart by letter case) |

The envelope's languageCode (Yespo\_Product\_Mapper::get\_language\_code()) is the main language of the site, from the translation provider or else the locale of the site: uk\_UA is uk, en\_US is en, pt\_BR is pt-BR, zh\_CN is zh-CN. Yespo keeps one catalog per language, so the language can be pinned per site: while the key catalog\_language of the option yespo\_product\_sync is set, it is the languageCode whatever the language of the site; the first Enable of the [product sync](#product-sync) stores it, a later Enable keeps it; the reset of an account change clears it.

The hash of a payload (kept in the table of the sync to skip unchanged products) leaves out action, updatedDate and remove.

**Translations.** A multilingual plugin is connected by a class implementing Yespo\_Translation\_Provider (get\_default\_language(), get\_translations($product)), set with the filter **yespo\_translation\_provider**. The default provider knows no translations.

**Use.** Yespo\_Product\_Mapper::prime\_caches($ids) reads the data of many products at once before they are mapped. A product is mapped in a request of its own site (Multisite: permalink settings and attribute taxonomies do not follow switch\_to\_blog()).

## Brand source

**Purpose.** The administrator chooses where the brand of a product comes from. The setting is per site, stored in the option yespo\_product\_sync (not in yespo\_options, so a key save does not replace it): brand\_source and, for an attribute by name, brand\_attribute.

| brand\_source | Source | Offered |
| :---- | :---- | :---- |
| product\_brand | Brands of WooCommerce (9.6+) | when the taxonomy exists |
| pwb-brand | Perfect Brands | when the taxonomy exists |
| yith\_product\_brand | YITH Brands | when the taxonomy exists |
| pa\_… | a global attribute of the store | every global attribute |
| attribute\_name | an attribute of the products themselves, found by its name | always |
| none | do not send | always |

While nothing is stored the source is product\_brand where that taxonomy exists, otherwise none.

**Saving.** AJAX action **yespo\_save\_product\_sync\_settings** (POST, nonce yespo\_save\_product\_sync\_settings\_nonce, on the plugin page as yespoVars.yespoSaveProductSyncSettingsNonce; capability manage\_options): brand\_source and brand\_attribute. A value that is not offered, an empty name, a name longer than 200 characters (counted after sanitizing) and a locked source are refused with {status, message} (status forbidden, invalid\_nonce, invalid\_source, invalid\_attribute, locked, not\_saved) and nothing is stored; a success answers the data below. A change sends nothing and queues nothing.

**Data for the page.** Yespo\_Product\_Brand\_Source::get\_settings\_data(): sources (value and label of everything offered now), source and attribute in force, locked, unavailable (the source in force is gone, for example its plugin was turned off). get\_label() names a source that is not offered any more: a brand plugin by its name, a deleted global attribute by its slug. The selector is part of the [section of the plugin page](#product-sync).

**Lock.** After the first Enable (locked\_org\_id is set) the source is view only, also after Disable and after an account change. The source in force is stored when the lock is set, so a later change of the default does not change it. The source of a global attribute follows the attribute: when its slug is renamed, the stored brand\_source moves to the new taxonomy, also while it is locked and while the product sync is off (a rename while the plugin is not active, or straight in the database, is not followed: the source is then unavailable).

**Brand of a product** (Yespo\_Product\_Brand\_Resolver::get()):

* a taxonomy of brands: from the product, for a variation from its parent; of several brands the first by name; of a hierarchy the assigned term, not its parent  
* a global attribute or an attribute by name: the value of the variation, otherwise (no value of its own, "Any …") the first value of the parent (global attribute: the first by name). The name of an attribute is compared without letter case  
* the attribute stays in tags as well  
* while the source is in use, a product without a brand has remove.fields "brand". With none, or while the source is gone, no brand is sent and none is removed

The filter **yespo\_product\_brand** (string|null $brand, WC\_Product $product, string $source) changes the brand; it runs only while a source is in use.

```php
add_filter( 'yespo_product_brand', function ( $brand, $product, $source ) {
	return $brand ?: 'No name';
}, 10, 3 );
```

## Product queue

**Purpose.** Changed products and variations are sent to the Yespo catalog in the background, without a request on the page of the person who changed them.

**Implementation.**

* **Queuing** (Yespo\_Products\_Queue::add($ids)): one row per product in the table yespo\_products\_queue, so several changes of one product are one send with the data it has at that moment. Ids are accepted only while the product sync is on. An Action Scheduler action of the hook yespo\_products\_process\_queue (group yespo-products) is queued when none of the site waits; the number of products does not change the number of actions. Product changes are queued by the hooks below.
* **Watcher:** every minute the export cron calls watch(): rows, or a [pass](#product-sync) in progress, without a waiting action get one (after the site was idle or a key was rejected, after a run that died, for rows queued while WooCommerce was off); while the account is paused the action is dated to the end of the pause.
* **Run** (Yespo\_Products\_Queue\_Runner): needs WooCommerce active on the site. One run at a time per site: the lock is the site option yespo\_products\_queue\_lock (the time it expires, 300 seconds, written with INSERT IGNORE; a stale lock is taken over). The rows are taken in portions of the batch size (500, filter **yespo\_products\_batch\_size**, 1 to 1000), the oldest first; the object cache of the process is cleared between portions. A further request is started only while its 20 second timeout fits into the 25 seconds of the run; while rows remain or a pass is in progress the next action is queued, delayed when the limit of requests per minute is used up. A row queued again while its product is being sent stays.

**What queues a product** (classes Yespo\_Product\_Hooks and Yespo\_Products\_Term\_Expansion, hooked in functions/functions.php). Only while the product sync is on; no request to Yespo is made and no catalog is read in the request that changes something. Several changes of a product in a request are one row.

| Change | WordPress and WooCommerce hooks |
| :---- | :---- |
| create or save of a product or variation (admin, quick and bulk edit, REST API, WP-CLI, CSV import, scheduled sale) | woocommerce\_new\_product, woocommerce\_update\_product, woocommerce\_new\_product\_variation, woocommerce\_update\_product\_variation |
| start and end of a scheduled sale of a product or variation (Action Scheduler actions of WooCommerce, where it has them; the hooks above cover the daily sales pass) | wc\_product\_start\_scheduled\_sale, wc\_product\_end\_scheduled\_sale |
| stock and availability, also after an order | woocommerce\_product\_set\_stock, woocommerce\_variation\_set\_stock, woocommerce\_product\_set\_stock\_status, woocommerce\_variation\_set\_stock\_status |
| publication, scheduled publication, trash and restore, also by code that uses WordPress only | transition\_post\_status (not for the auto-draft of a new product) |
| permanent deletion | before\_delete\_post (reads the variations), deleted\_post (queues the ids) |
| category, brand, attribute value, product type or catalog visibility added to a product or taken from it, also by the deletion of the term | added\_term\_relationship, deleted\_term\_relationships |
| name, slug or parent of a category, of a term of the brand taxonomy in use or of an attribute value | edit\_terms, edited\_term |
| deletion of a category that has child categories (their path changes) | pre\_delete\_term, delete\_term |
| an attribute renamed (name or slug); a new slug also moves the [brand source](#brand-source) that names it | woocommerce\_attribute\_updated |

* **With the variations:** a product brings all its variations, in any status; a variation only itself. A variable product is never sent itself. WooCommerce saves the parent after some changes of one variation (price range, stock status): then all its variations are queued and the unchanged ones are not sent again.
* **Writing:** the ids are kept in memory per site and written at the end of the request (shutdown), after an Action Scheduler action (action\_scheduler\_after\_execute) and whenever 500 are collected on a site; the variations are read then, with one query. On a network they go to the queue of the site they were changed on, also after switch\_to\_blog(); not for a site that does not have the plugin active.
* **Changed terms:** the request only queues an action of the hook **yespo\_products\_expand\_term** (group yespo-products; arguments taxonomy, term id or 0 for every term of the taxonomy, product id to go on after). It queues the products of the term, for a category also those of the categories under it, and their variations, 500 products per query and at most 20 seconds per run, then queues its continuation. A term has one waiting pass from the start; a continuation stops when one waits. It does nothing while the product sync is off, without WooCommerce or when the taxonomy is gone. An attribute taxonomy that the running process has not registered (the attribute was created or renamed after it started) while the attribute is in the WooCommerce table is not gone: the action is queued again with a delay of 60 seconds, for a later process.
* **Not caught by the hooks:** changes written straight to the database or to the post meta without saving the product, changes made while the plugin is not active on the site (the activation queues the catalog again), changes of shop settings that alter every product (currency, taxes, permalinks), a product image deleted from the media library, and set\_post\_thumbnail() or delete\_post\_thumbnail() called without saving the product. The nightly pass finds them within a day (see [Product Sync](#product-sync)).
* **WooCommerce off:** only the WordPress hooks fire; the ids wait in the queue until WooCommerce is active again. A term renamed meanwhile is not expanded later, so its products are not queued for it.

**What is sent.**

* A product of the catalog (see [Product mapping and catalog rules](#product-mapping-and-catalog-rules)): the full payload, create or update; nothing when Yespo already accepted the same data.
* A product that is not of the catalog, has a row in yespo\_products\_sync and still exists: the action of its reason (see [Product mapping and catalog rules](#product-mapping-and-catalog-rules)). By default (trash, draft, hidden, no price and so on) update with productId, updatedDate and isInStock 0 only; once, until something changes.
* A product that no longer exists and has a row, or whose action is delete: a row of the type product in yespo\_pending\_deletes. When a product with such a row is wanted in Yespo again (the type changed back, it was published again), the runner drops the row and sends the product even if its data did not change. The sender takes the lock of the queue for its request, so a deletion and a send of a product never go at the same time; while a run is at work it tries again 10 seconds later. While the product sync is on, the sender of the pending deletions (see [Order deletion](#order-deletion)) sends DELETE /api/v1/products for up to the batch size of them in one request, before the contacts and orders, and removes their rows from yespo\_products\_sync; a rejected one is marked failed there. It shares the limit of 60 requests per minute and the pause.
* Anything else: nothing.

**Sync failures.**

* No response, 429, 5xx: the products stay in the queue and are sent after the pause of the account (see [Pause and retries](#pause-and-retries)), with no limit of attempts. After a 413, or the third timeout, 5xx or network error in a row, the batch is halved (option yespo\_products\_queue\_state) until a request succeeds.
* 401: the site is idle, nothing is sent and the rows stay until a key works. The same for every other reason of an idle site (see [Site state](#site-state)), among them a copy of a site whose account is held by another site.
* A rejected product, or a request of changed products rejected as a whole (400, 403): the products are marked failed in yespo\_products\_sync, leave the queue and get a line PRODUCTS REJECTED in the [local log file](#local-log-file).

**Turning off and other events.**

* Product sync off: the hooks collect nothing, the queue accepts nothing and is emptied by the next run.
* Deactivation of the plugin: the actions of the group are cancelled, the rows stay. Activation with the product sync on: every published product and variation and every product of yespo\_products\_sync is queued again (with a [pass](#product-sync) unfinished, only those it is already past), so deletions and changes made meanwhile are found; unchanged products are not sent.
* New account (see [Product sync state](#product-sync-state)): the queue and the actions are removed. A key save of another account or a takeover of an account (Yespo\_Account::reset\_run\_state()) also drops the pending deletions, of contacts, orders and products; when only a read of the state notices another orgId (reset\_for\_account()), the pending deletions stay.
* Multisite: every site has its own queue, actions and lock. The queue of a copied site is not sent while the copy is idle and is dropped when the copy gets its own account.
* The uninstallation drops the queue table and removes the options yespo\_products\_queue\_lock and yespo\_products\_queue\_state, the actions of the group and the group itself.

## Multisite: one account per site

* The plugin is activated per site. The activation hook refuses a network activation with wp\_die() before anything is created (under WP-CLI the message adds that the plugin has to be activated again on the current site, where WP-CLI deactivated it); the Network Deactivate of an installation that was network-activated before deactivates every site of the network (in one loop over all sites, without a limit of 100)  
* Every site has its own Yespo account. Orders of the sites of a network share their numbers and Yespo replaces an order with the same number, so one account must not be used by two sites. The class Yespo\_Account\_Registry keeps one row per account in the network options table (sitemeta): the key yespo\_account\_{orgId}, the value the id of the site that holds the account  
* A site is registered when the plugin is activated on it, by the network step of the update, when its orgId is first known to the migration, by a key save whose answer has an orgId (before the key is stored) and by set\_orgId() of the cron when it saves an orgId the site did not have. The current holder keeps the account while its site exists (a site that is archived, marked as spam or deactivated in Network Admin keeps it, because those flags can be taken back; only a site that no longer exists gives it up), has the plugin active (in its active\_plugins or the network-activated ones) and has the same orgId; otherwise the registering site takes the row over. A row is added only when absent and then read again from the database; the first row wins and duplicates are removed  
* A site whose account row points to another site is idle with the reason account\_taken (see [Site state](#site-state)): nothing is sent, the changes made there are flagged, and its activation sets no flags. A site without an orgId, or an account without a row, is not taken  
* A key save registers the new account before it stores the key (method register() with the orgId of the account/info answer): a refused key changes nothing. After a save with another orgId the row of the old account is deleted by release\_account() only when it points to this site. A site that gets its orgId later (a key saved without one, or an installation of version 1.2.2) is registered by set\_orgId(). The site deletion removes all rows that point to the site  
* A cloned site (a copy of a site made by a duplicator, which copies the options, the plugin tables, the order data and the scheduled actions of the source): its stored account, its stored states, its cron events, its retry jobs and its flags are the ones of the source. The registry check is the first account check of the site, so the copy is idle as account\_taken whatever it carries: it sends nothing and prints no tracking or web push script, and a retry job that runs on it sends nothing: it is dropped (RETRY DROPPED) and its item is flagged at the site it is aimed at when that is another site (see [Pause and retries](#pause-and-retries)). The source keeps working and keeps its own jobs. The copy is connected with its own key: when the key is of another account, the state of the site is reset and its export starts from the beginning with its own cursors; when it is the account of the source, it is refused while the source is a valid holder (the source still exists, whether it is archived, marked as spam or deactivated in Network Admin, has the plugin active and has the same orgId) and takes the account over when it is not. A whole network copied, a site moved to another network and a single site copied to a staging site are not detected  
* A single site (not a network) has no registry and no refusal  

## Site deletion (Multisite)

When a site is deleted, the filter wpmu\_drop\_tables adds the twelve tables of the plugin of that site and the table of an earlier version, yespo\_removed\_users (a site that was not updated yet still has it), to the tables WordPress drops, and the action wp\_delete\_site deletes the user meta {blog prefix}yespo\_contact, {blog prefix}yespo\_change\_pending and {blog prefix}yespo\_product\_sync\_notice of that site in one query and the account rows the site held in the registry. Nothing is sent to Yespo: the data stays in the account. The handlers run only where the plugin is loaded in the request that deletes the site; the uninstallation removes what they would have removed (see [Plugin uninstallation](#plugin-uninstallation)).

# Web tracking

## Frontend events (via [eS.js](http://eS.js) function)

* **CategoryPage**: sends the category name when a user opens a category page. The value is retrieved in the class Yespo\_Category\_Event and passed to Yespo via the method sendCategory().  
* **ProductPage**: sends the product ID, price, and availability when a user opens a product page. The value is retrieved in the class Yespo\_Product\_Event and passed to Yespo via the method sendProduct().  
* **MainPage**: sends "MainPage" when the homepage is opened. The value is retrieved in the class Yespo\_Front\_Event and passed to Yespo via the method sendFront().  
* **NotFound**: sends "NotFound" for 404 pages. The value is retrieved in the class Yespo\_NotFound\_Event and passed to Yespo via the method sendNotFound().  
* **StatusCartPage**: sends "StatusCartPage" when the cart page is opened. The value is retrieved in the class Yespo\_Cart\_Event, where the method get\_cart\_page() checks whether the current page is the cart. Then, it is passed to Yespo via the method sendCart().  
* **CustomerData**: sent from the browser via the method userData() for a logged-in customer (staff included) whose contact has a valid mark of this site (Yespo\_Marks::is\_contact\_marked()), at most once per browser tab and site: the sessionStorage key yespo\_customer\_data\_sent\_{blog id} holds the id of the customer it was sent for, and it is set only after the event was sent (a registration whose mark is written after the redirect gets CustomerData on the next page). The data (externalCustomerId, user\_email, user\_name, user\_phone) is read from the saved WooCommerce customer by the class Yespo\_User\_Event and passed to the page by the class Yespo\_Web\_Tracking\_Aggregator. A customer without a mark of this site (for example one who is marked only on another site of the network) is anonymous here until the first order is sent. There is no server-side CustomerData, no webcontact request and no user\_auth\_label user meta any more (the update and the uninstallation still delete the meta of 1.2.2)

For the block-based cart and checkout, requests to the WooCommerce Store API (/wc/store/v1/batch) are intercepted by the method interceptFetch() to refresh the cart data.

## Backend events (via curl at https://tracker.yespo.io/api/v2)

* **StatusCart:**  
  * Product addition to cart is tracked by the WooCommerce hook woocommerce\_add\_to\_cart. The method add\_to\_cart\_event() of the class Yespo\_Cart\_Event forms and sends the data to Yespo  
  * Product quantity change is tracked by the WooCommerce hook woocommerce\_after\_cart\_item\_quantity\_update. The method after\_cart\_item\_quantity\_update() of the class Yespo\_Cart\_Event forms and sends the data to Yespo  
  * Product removal from the cart or clearing the cart is tracked by the WooCommerce hook woocommerce\_cart\_item\_removed. The method cart\_item\_removed() of the class Yespo\_Cart\_Event forms and sends the data to Yespo.  
* **PurchasedItems**:  
  * Tracked by the hook woocommerce\_thankyou when a user completes an order on the checkout page and is redirected to the thank you page. The method send\_order\_to\_yespo() of the class Yespo\_Purchased\_Event forms and sends the data to Yespo, once per order (the transient yespo\_purchase\_sent\_{order id}, one day, so a reload of the thank you page sends nothing). The purchase carries the cart GUID of this visitor; without one it gets a new GUID

The cart GUID is kept per visitor in the WooCommerce session (keys yespo\_cart\_guid and yespo\_cart\_events), not in yespo\_options; without a WooCommerce session (admin, cron, REST) nothing is written. The repeat protection of the cart events (the same event within 3 seconds) is kept in the same session, so visitors do not hide each other's events. An emptied cart sends an empty StatusCart with the stored GUID.

The webId of the server events is the sc cookie the tracker sets in the browser (read from the request by the method get\_webId() of the class Yespo\_User\_Event); without the cookie no server event is sent. No PHP session is started, and the AJAX action save\_webid of 1.2.2 does not exist. The tenantId parameter is the siteId stored in the yespo\_tenant\_id key of the yespo\_options option, added to events via the method get\_tenant\_id\_from\_options() of the class Yespo\_Web\_Tracking\_Script.

A site that cannot send (no key, key rejected, account taken, archived) prints no tracker and no web push script, sends no server events, and the tracking AJAX actions answer an error.

## Tracking domain

After authorization the class Yespo\_Web\_Tracking\_Script registers the host of the site (the stored home option, not home\_url(), which follows the scheme of the current request; normalized by the class Yespo\_Site\_Url: lower case, no trailing dot, internationalized names in punycode when the intl extension exists, www kept, no scheme, port or path) with POST [https://yespo.io/api/v1/site/domains](https://yespo.io/api/v1/site/domains) in the method register\_domain(). The answer decides:

* **200 or 201 with siteId** – the siteId is stored in yespo\_tenant\_id (replacing the old one) and the state yespo\_tracking\_domain\_state is removed. Yespo answers "Already exists" with the siteId of the organization to any domain when the organization has one, so the answer does not prove that this host is registered
* **A 2xx without siteId** (a stored siteId is kept) or **a failure that will not change by waiting** (400 and other 4xx except 401 and 429) – yespo\_tracking\_domain\_state = {code, message, time} ("tracking domain not registered")
* **401** – the key is rejected, the site cannot send (see [Site state](#site-state)); the state and the stored host stay as they are
* **No response, timeout, 429, 5xx** – no state is stored. At the key save, "Try again" and the key check of the plugin page (a missing siteId) the stored host becomes pending, and the hourly check below registers again; the hourly check itself keeps the old host and tries again at its next run

After a 2xx the method refresh\_held\_domain() reads GET [https://yespo.io/api/v1/site/domains](https://yespo.io/api/v1/site/domains) (the domain Yespo holds: one object {domain, siteId}) and stores the domain in yespo\_held\_domain; a failed read keeps the old value. The tracking script itself (GET /v1/site/script) is fetched only at the key save and by "Try again": it is not tied to a domain, and fetching it again would turn App Inbox off.

## Site address check

yespo\_options holds the origin the web push was registered for (yespo\_webpush\_origin: scheme, host, port) and the host the tracking domain was registered for (yespo\_tracking\_host). Both are written after an answer that decides the call (2xx, or a failure that will not change); after a key save or "Try again" that got no such answer they are set to pending. The hourly cron job yespo\_script\_cron\_event calls Yespo\_Site\_Url::watch() after the log cleanup (only for a site that can send; an idle site does nothing):

* a value that is absent (a site set up by 1.2.2) is only stored, without a call to Yespo
* origin differs from the stored one (or pending) – web push is registered again, the stored script is replaced
* host differs (or pending) – the tracking domain is registered again, the held domain is read, and yespo\_address\_changed = {old, new, time} is stored once per new host
* a temporary error keeps the old value, so the next run tries again

# Web push functionality

## Retrieving and storing data

After the plugin is updated or user is authorized for the first time via API key, the plugin:

1. Sends a POST request to [https://yespo.io/api/v1/site/webpush/domains](https://yespo.io/api/v1/site/webpush/domains) with the following parameters using the method send\_post\_data() of the class Yespo\_Web\_Push:  
   * domain  
   * serviceWorkerName  
   * serviceWorkerPath  
   * serviceWorkerScope  
2. The answer body is read: HTTP 200 with a non-empty errors object ("Domain can't be reached", "Domain already in use") is a failure, like 400 (the host belongs to another organization). The site then has "web push unavailable": the label yespo\_webpush\_label\_400 and Yespo's message as is (yespo\_webpush\_message) are stored, the stored web push script is removed, and nothing retries until the key is saved again, "Try again" succeeds or the origin of the site changes (see [Site address check](#site-address-check)); a successful registration removes the label and the message. A temporary error (no response, 429, 5xx) or a 401 stores no such state; a 500 at the key save or "Try again" starts the short retry of the 500 labels (yespo\_webpush\_label\_500, a few minutes, by the export cron), and the stored origin becomes pending so that the hourly check registers again. Any other answer (for example 404) only stops the registration, without the label. After a decisive answer the origin of the site is stored in yespo\_webpush\_origin. The plugin page tells this state with the same text everywhere: the status line, the answers of its requests and the poll show Yespo's message as "Web push is unavailable: ...", and then neither a "configured" message nor the "Try again" form is shown (see [Admin notices and status line](#admin-notices-and-status-line))
3. If the registration went through, the plugin sends a GET request to [https://yespo.io/api/v1/site/webpush/script?domain=](https://yespo.io/api/v1/site/webpush/script?domain=)...  
   * If the response is 200, the returned JSON object contains:  
     * Script is added to options via add\_script\_to\_options()  
     * serviceWorker is saved to the file push-yespo-sw.js at the path from the serviceWorkerPath property using the method write\_script\_to\_file()  
4. After the data is saved, the plugin page displays the confirmation message

## Using web push scripts

If the scripts are saved, the plugin automatically inserts the value of yespo\_webpush\_script from the yespo\_options into the \<head\> of the site using the wp\_head hook and the method get\_script\_from\_options() of the class Yespo\_Web\_Push.

This enables the automatic display of the Web Push subscription form in the upper left corner of the browser.

# App Inbox

App Inbox mode of the site tracking script is switched on the plugin page (the App Inbox section). The request is processed by the hook wp\_ajax\_change\_configuration\_status (only for users with the manage\_options capability), which calls the method toggle\_app\_inbox() of the class Yespo\_Web\_Tracking\_Script\_Configuration:

* **Enabling** replaces eS('init') in yespo\_tracking\_script of the yespo\_options with eS('init', {APP\_INBOX: true}, {getAuthTokenCallback: ..., language: '...'}). The language is the first two letters of the site locale (get\_locale())  
* **Disabling** restores eS('init')  
* The current status is determined by the presence of APP\_INBOX: true in the script. Both actions are sent to [remote logging](#remote-logging) (APP\_INBOX\_ENABLED, APP\_INBOX\_DISABLED)

On the site, the tracking script calls getAuthCallback() of the class YespoTracker, which requests a token from the backend (hooks wp\_ajax\_yespo\_get\_app\_inbox\_auth\_token\_action and wp\_ajax\_nopriv\_yespo\_get\_app\_inbox\_auth\_token\_action). The method get\_auth\_token() sends externalCustomerId, email and phone (billing\_phone) of the current user to POST [https://yespo.io/api/v1/auth/contact/token](https://yespo.io/api/v1/auth/contact/token) and returns the token.

# Logging

## Remote logging

The class Yespo\_Logging\_Remote sends plugin events to POST [https://events.yespo.io/logs/v1/plugin](https://events.yespo.io/logs/v1/plugin) (Basic authorization with the API key). The request body contains orgId (yespo\_orgId, see [Cron export tasks](#cron-export-tasks)), typeCMS, message, log\_level (INFO or ERROR), errorMessage and data: the site domain and, when present, requestBody, responseBody, statusCode and offset.

Logged events (message):

* API key connection: ADD\_API\_KEY\_SUCCESS / ADD\_API\_KEY\_FAILED  
* Site domain and tracking script: ADD\_DOMAIN\_\*, GET\_SCRIPT\_\*, INSERT\_SITE\_SCRIPT\_\*  
* Web push: ADD\_WEB\_PUSH\_DOMAIN\_\*, GET\_WEB\_PUSH\_SCRIPT\_\*, INSERT\_WEB\_PUSH\_SCRIPT\_\*, ADD\_SERVICE\_WORKER\_SUCCESS / ADD\_SERVICE\_WORKER\_FAILED (the service worker file could not be written)  
* Data export: SEND\_CONTACTS\_BULK\_\*, SEND\_ORDERS\_BULK\_\*, DATA\_SYNC\_FAILED  
* Order deletion: CUSTOM\_LOG\_DELETE\_YESPO\_ORDERS\_ERROR (failures only, see [Order deletion](#order-deletion))  
* Contact deletion and erasure: CUSTOM\_LOG\_DELETE\_YESPO\_CONTACTS\_ERROR (failures only, see [GDPR deletion](#gdpr-deletion))  
* Web tracking: WEB\_TRACKING\_STATUSCART\_\*, WEB\_TRACKING\_PURCHASED\_ITEMS\_\*, WEB\_TRACKING\_CUSTOMER\_DATA\_\*, WEB\_TRACKING\_FAILED  
* App Inbox: APP\_INBOX\_ENABLED, APP\_INBOX\_DISABLED
* Product sync: PRODUCT\_SYNC\_ENABLED, PRODUCT\_SYNC\_DISABLED, PRODUCT\_SYNC\_FAILED (data: the domain only; see [Product Sync](#product-sync))
* Product requests: SEND\_PRODUCTS\_BULK\_SUCCESS / SEND\_PRODUCTS\_BULK\_FAILED, DELETE\_PRODUCTS\_BULK\_SUCCESS / DELETE\_PRODUCTS\_BULK\_FAILED

**Product requests** (method products\_bulk(), called by the runner of the [product queue](#product-queue) and by the sender of the pending deletions): one event for every request of the Products API that was answered or got no response. SUCCESS is an answer about the products, also with rejected ones; everything else is FAILED, with "Error {code}" or "Error no response: …" in errorMessage. None is written for a wait of the limit of requests, a refused call or a 401. The data holds domain, then offset (the id of the last product of a send) or productsCount and productIds (a delete), then responseBody and statusCode. responseBody is the summary and the rejected items of the answer (no accepted items; another body as it is), cut to 2000 bytes; statusCode is a string like "200 OK" or "0 No response". The request body is never logged. The log call takes only the time the run has left (10 seconds at most) and none is made when no time is left.

A failed attempt of a runtime or retry send (and of a bulk export batch) is sent with the same messages as before (DATA\_SYNC\_FAILED, SEND\_CONTACTS\_BULK\_FAILED, SEND\_ORDERS\_BULK\_FAILED); a network error or timeout is now sent too, with the errorMessage "Error no response: ..." (method export\_no\_response()). A temporary error of a send made in the request of a customer is not logged there: the retry job writes it (the first failure is kept with the job). Data errors (400) are logged in the request. Every remote log call has a 10 second timeout (60 before).

Suffixes: \_SUCCESS for INFO; \_FAILED (web tracking events: \_ERROR) for ERROR.

## Local log file

The class Yespo\_Logger writes to wp-content/uploads/yespo-cdp/yespo.logs.{MM}{YYYY}.txt (one file per month). The directory is created on the first write and protected with .htaccess (Deny from all). The file contains web tracking requests (StatusCart, PurchasedItems, CustomerData), tracking and web push script requests, bulk export results and errors. It also gets CHANGE FLAGS (a flag batch that Yespo refused or partly rejected, or whose flags could not be set), ACCOUNT REGISTRY (the account row could not be written), NOT SENT (a send refused by the site state, see [Site state](#site-state)), RETRIES EXHAUSTED, RETRY DROPPED (the site of a job does not send any more), RETRY-AFTER CAPPED (see [Cron export tasks](#cron-export-tasks)), PENDING DELETE (a deletion of an order, a contact or products that Yespo answered finally with an error), PENDING DELETE FAILED (a deletion that could not be recorded) and LOG INSERT FAILED (a row of the delete log or of the pending deletes could not be written, see [Order deletion](#order-deletion)). It also gets PRODUCTS REJECTED and PRODUCT NOT SENT (see [Product queue](#product-queue) and [Product Sync](#product-sync)), PRODUCT SYNC FAILED (a pass that stopped with an error), MIGRATION (see [Plugin update and data migration](#plugin-update-and-data-migration)), FLAG FAILED (the orders of a deleted or erased user could not be searched for or flagged, see [Orders of a deleted user](#orders-of-a-deleted-user)) and MARKS (the user or order meta of the marks and flags could not be written or deleted, or the order cache could not be cleared, see [Sent marks](#sent-marks)).

The daily cron job yespo\_remove\_old\_logs (method remove\_old\_logs()) removes entries older than 3 days from the current month's file.

## Exported data log

Every exported batch is written to the table yespo\_curl\_json. The hourly cron job yespo\_script\_cron\_event removes entries older than 30 days (method remove\_old\_json\_log\_entries() of the class Yespo\_Export\_Orders).

# Translations

Interface strings use the text domain yespo-cdp, loaded with load\_plugin\_textdomain() from the languages directory. Translations are included for bg\_BG, de\_DE, es\_ES, fr\_FR, it\_IT, pl\_PL, pt\_PT, ro\_RO and uk; the template is languages/yespo.pot. Strings of the admin JavaScript are passed to the page by the method localize\_template() of the class Yespo\_Localization.

# Plugin uninstallation

uninstall.php uses plain WordPress functions and $wpdb (the plugin classes are not loaded) and sends nothing to Yespo. On a network it goes through every site of the current network, archived, spam and deactivated sites, and sites that are not dropped yet, included (without the limit of 100 sites), whether or not the plugin was active there. For every site it removes:

1. The tables (prefix of the site \+):  
   yespo\_auth\_log, yespo\_contact\_log, yespo\_curl\_json, yespo\_errors, yespo\_export\_status\_log, yespo\_order\_log, yespo\_pending\_deletes, yespo\_products\_queue, yespo\_products\_sync, yespo\_queue, yespo\_queue\_items, yespo\_queue\_orders, and yespo\_removed\_users of earlier versions (a site that was not updated yet still has it)  
2. Order metadata in both order storages (postmeta and wc\_orders\_meta, in chunks): sent\_order\_to\_yespo, yespo\_order\_time, yespo\_customer\_removed, yespo\_bad\_request, yespo\_change\_pending. The flag of the orders of deleted users (yespo\_removed\_customer) is kept on purpose, so that a reinstalled plugin does not send those orders again  
3. Options: yespo\_options, yespo-version (the plugin version, stored on every load of the site by ActDeact::upgrade\_procedure(), hook init), yespo\_db\_version, yespo\_site\_state, yespo\_send\_pause, yespo\_send\_attempt\_{hash}, yespo\_reexport\_pending, yespo\_export\_lock, yespo\_export\_tick, yespo\_pending\_delete\_lock, yespo\_export\_last\_run, yespo\_orders\_window\_since, yespo\_migration\_state, yespo\_migration\_lock, yespo\_network\_migration\_lock (an option of the main site), the product sync options yespo\_product\_sync (state, brand source and its lock), yespo\_products\_rate\_window, yespo\_products\_queue\_lock and yespo\_products\_queue\_state, the transients whose names start with yespo\_, and the translation notice options of versions up to 1.3.1 (i18n\_notice\_yespo-cdp\_promo\_hide and i18n\_notice\_yespo-cdp\_{locale})  
4. Cron jobs yespo\_export\_data\_cron, yespo\_script\_cron\_event and yespo\_remove\_old\_logs  
5. The jobs of the plugin (hooks whose names start with yespo\_: retries, migration batches, the sender of the pending deletions and the actions of the product sync) in the Action Scheduler tables of the site, with their log rows, and the groups yespo and yespo-products when no job uses them any more  
6. The capabilities that version 1.2.2 added to the roles  
7. The folder yespo-cdp of the uploads of the site (wp\_upload\_dir() after switching to the site, so wp-content/uploads/sites/N/yespo-cdp/ on a sub-site): log files, which hold customer data, and the web push service worker  

Once, after the loop (a single site: the user meta part only):

* User metadata of the shared user tables: yespo\_contact\_id, yespo\_bad\_request, user\_auth\_label, and the per-site keys {base prefix}yespo\_contact, {base prefix}yespo\_change\_pending and {base prefix}yespo\_product\_sync\_notice (main site) and {base prefix}N\_yespo\_contact, {base prefix}N\_yespo\_change\_pending and {base prefix}N\_yespo\_product\_sync\_notice (site N), also of sites that no longer exist  
* Network options (sitemeta): the account registry rows yespo\_account\_{orgId}, yespo\_network\_version, yespo\_network\_active\_sites and yespo\_network\_step\_progress  
* The plugin tables of sites that were deleted without the plugin cleaning them (the table names {base prefix}N\_yespo\_..., where no site N exists and the table {base prefix}N\_options does not exist either); the tables of existing sites, also of another network, are not touched  

If the user reinstalls the plugin, the configuration process starts from scratch and every connected site exports its contacts and orders again. The product sync is off until it is enabled again, and the products are then sent again.

### 

### 🌿 Branch Structure

This project uses **Git Flow** workflow:
- **`main`** - Production-ready code, stable releases
- **`develop`** - Active development branch, all PRs should target this branch
- **Feature branches** - Created from `develop` for new features or fixes

**Release:**
- The version is updated in `yespo.php` (the `Version` header and `YESPO_VERSION`)
- A pull request from `develop` to `main` is merged
- `readme.txt` (WordPress.org) is in the repository root; the release updates its `Stable tag`, `Tested up to` and changelog
- The package is published to WordPress.org (`trunk` and a version tag in SVN)
- Git tags are not used

### 🚀 Quick Start

## Prerequisites

Before you begin, you'll need the following:

* Wordpress: version 6.5.5 Download it if you haven't already.  
* WooCommerce: version 8.2 or newer (the header of yespo.php says WC requires at least: 8.2)  
* Setup test store with PHP 7.4  
* Download and install Yespo CDP plugin from Wordpress repository to your test store

Ensure the presence of these [hooks, tables, and functions](https://docs.yespo.io/docs/installing-plugin-woocommerce-sites#hooks-tables-functions-and-other-wordpress-and-woocommerce-components).

## Local Development Setup

1. **Clone the Repository**
   ```bash
   git clone --branch develop https://github.com/Yespo-CDP/yespo-woocommerce.git
   cd yespo-woocommerce
   ```

2. **Set Up Development Environment**
   ```bash
   # Install PHP dependencies
   composer install
      
   # Update autoload
   composer dumpautoload -o
   ```

3. **Configure WordPress Environment**
   - Set up a local WordPress installation
   - Install and activate WooCommerce
   - Install the plugin Yespo CDP
   - Configure your Yespo API credentials

### 📝 Contributing

#### Branch Naming
- `feature/description` - for new features
- `fix/description` - for bug fixes
- `docs/description` - for documentation updates
- `refactor/description` - for code refactoring
- `security/description` - for security fixes

#### Commit Messages
Follow conventional commits:
```
type(scope): description

Example:
feat(api): add webhook for order updates
fix(ui): resolve API key validation issue
docs(readme): update installation instructions
refactor(export): improve user data export performance
```

#### Pull Request Process

1. **Create a Feature Branch from `develop`**
   ```bash
   git checkout develop
   git pull origin develop
   git checkout -b feature/your-feature-name
   ```

2. **Make Your Changes**
   - Follow our [coding standards](#-coding-standards)
   - Update documentation if needed
   - Add tests for new functionality

3. **Submit Pull Request to `develop`**
   - Push your branch: `git push origin feature/your-feature-name`
   - Create a Pull Request **targeting the `develop` branch** with:
     - **Clear title** describing the change
     - **Detailed description** explaining:
       - What problem does this solve?
       - What changes were made?
       - How to test the changes?
     - **Screenshots** for UI changes
     - **Link to related issues**

### 🔧 Coding Standards

#### PHP & WordPress

#### File Organization
```
yespo-cdp/
├── assets/             # Frontend assets (CSS, JS, images)
├── backend/            # Admin panel functionality
│   ├── views/          # Admin templates
│   └── ActDeact.php    # Activation/deactivation hooks
├── engine/             # Core plugin engine
├── functions/          # WordPress hooks and functions
├── integrations/       # External service integrations
│   ├── esputnik/       # Yespo API integration
│   ├── products/       # Product sync
│   ├── webpush/        # Yespo WebPush integration
│   └── webtracking/    # Web tracking, App Inbox and logging
└── languages/          # Translation files
```

Class loading: on every request `engine/Initialize.php` runs `initialize()` of the classes under `backend/` only (in the admin). The classes under `integrations/` are plain classes: the Composer autoloader loads them on first use and they are wired by explicit hooks in `functions/functions.php`. Do not add `initialize()` to a class under `integrations/`: nothing would ever call it. The filter `yespo_classes_to_execute` receives the `backend/` classes only.

#### Code Style
- **90 characters** line length (max 120)
- **Tabs** for indentation (WordPress Coding Standards). Existing files with spaces or mixed indentation are converted to tabs when they are changed, in a separate formatting-only commit
- Use **meaningful names** (avoid single letters except in loops)
- Follow **WordPress Coding Standards**
- Use **proper sanitization** for all user inputs

#### Naming Conventions

**Classes:**
```php
// ✅ Component classes - descriptive names with Component suffix
class Settings_Page extends Base {
    // Component logic here
}

// ✅ Service classes - descriptive names
class Yespo_Account {
    // Service logic here
}

// ✅ Integration classes - descriptive names with service prefix
class Yespo_Contact_Mapping {
    // Integration logic here
}
```

**Functions:**
```php
// ✅ WordPress hooks - descriptive names with function suffix
function yespo_check_api_authorization_function() {
    // Function logic here
}

// ✅ Helper functions - descriptive names
function yespo_get_settings() {
    // Helper logic here
}
```

**Interfaces:**
```php
// ✅ Interface naming - descriptive names with I suffix
interface Yespo_Integration_I {
    public function initialize();
}
```

#### Security Guidelines
```php
// ✅ Proper sanitization
$api_key = sanitize_text_field(wp_unslash($_POST['yespo_api_key']));

// ✅ Nonce verification
if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'action_name')) {
    return;
}

// ✅ Capability checks
if (!current_user_can('manage_options')) {
    return;
}

// ✅ Prepared statements for database queries
$wpdb->prepare("INSERT INTO %i (api_key, response, time) VALUES (%s, %s, %s)", ...);
```

### JavaScript & Frontend

#### File Organization
```
assets/
├── build/                # Source files
│   ├── plugin-admin.css  # CSS file
│   ├── plugin-admin.js   # JavaScript file administration functionality
│   └── plugin-public.js  # JavaScript file for webtracking functionality
└── images/               # Images, icons
```

#### Code Style
- Use **ES6+** features
- Follow **WordPress JavaScript Coding Standards**
- Use **meaningful variable names**
- Add **error handling** for all API calls

#### Component Guidelines
```javascript
// ✅ Good: Clear component structure
class YespoAdmin {
    constructor() {
        this.apiKey = '';
        this.init();
    }
    
    init() {
        this.bindEvents();
        this.checkAuthorization();
    }
    
    bindEvents() {
        // Event binding logic
    }
}
```

### 🐛 Bug Reports

Found a bug? Help us fix it by providing detailed information.

#### Before Reporting
- Check if the issue already exists in [GitHub Issues](https://github.com/Yespo-CDP/yespo-woocommerce/issues)
- Make sure you're using the latest version
- Try to reproduce the issue consistently
- Check WordPress and WooCommerce compatibility

#### Bug Report Template
Use the GitHub bug report template when creating an issue. Include:
- WordPress version
- WooCommerce version
- PHP version
- Plugin version
- Steps to reproduce
- Expected vs actual behavior
- Error logs if applicable

### 💡 Feature Requests

Have an idea for improvement? We'd love to hear it!

#### Feature Request Template
Use the GitHub feature request template when suggesting new features. Include:
- Problem statement
- Proposed solution
- Implementation ideas
- Use cases

### 🔒 Security

#### Reporting Security Issues
**Do not report security vulnerabilities through public GitHub issues.**

Instead, please email us directly at: **support@yespo.io**

Include:
- Description of the vulnerability
- Steps to reproduce
- Potential impact
- Suggested fix (if any)

#### Security Guidelines for Contributors
- **Never commit** API keys, passwords, or secrets
- Use **WordPress options** for storing sensitive configuration
- **Validate all inputs** and sanitize user data
- Follow **WordPress security best practices**
- Keep dependencies up to date
- Use **nonces** for all forms and AJAX requests
- Implement **capability checks** for admin functions

### 🤝 Community Guidelines

#### Code of Conduct
- **Be respectful** and inclusive
- **Focus on constructive feedback**
- **Help newcomers** feel welcome
- **Assume good intentions**
- **No harassment** or inappropriate behavior

#### Getting Help
- 📖 Check the [documentation](https://yespo.io/support)
- 💬 Ask questions in GitHub Discussions
- 📧 Contact us at support@yespo.io
- 🐛 Report bugs through GitHub Issues

### 📊 Issue Management

#### 🏷️ Labels We Use

| Label | Description | Used For |
|-------|-------------|----------|
| `bug` | Something isn't working | Bug reports |
| `feature` | New feature request | Feature requests |
| `enhancement` | Improvement to existing feature | Enhancements |
| `documentation` | Documentation needs update | Docs updates |
| `good first issue` | Good for newcomers | Beginner-friendly |
| `help wanted` | Extra attention needed | Community help |
| `question` | General questions | Q&A |
| `priority: critical` | Urgent fix needed | Critical bugs |
| `priority: high` | Should be fixed soon | Important issues |
| `priority: medium` | Normal priority | Standard issues |
| `priority: low` | Can wait | Minor issues |
| `status: waiting-for-feedback` | Needs more info | Pending response |
| `status: in-progress` | Being worked on | Active work |
| `scope: api` | Backend/API related | API changes |
| `scope: ui` | Frontend/UI related | UI changes |
| `scope: docs` | Documentation related | Docs changes |
| `scope: integration` | Yespo integration related | Integration changes |
| `scope: webtracking` | Web tracking related | Tracking changes |

#### 📝 Issue Templates

We provide several issue templates to help you report issues effectively:

- **🐛 Bug Report** - For reporting bugs and issues
- **💡 Feature Request** - For suggesting new features
- **❓ Question** - For asking questions about the plugin

Each template includes specific sections to help us understand and address your request quickly.

### 📞 Support Channels

- **🐛 Found a bug?** → [Create a Bug Report](https://github.com/Yespo-CDP/yespo-woocommerce/issues/new?template=bug_report.md)
- **💡 Have a feature idea?** → [Submit a Feature Request](https://github.com/Yespo-CDP/yespo-woocommerce/issues/new?template=feature_request.md)
- **❓ Need help?** → [Ask a Question](https://github.com/Yespo-CDP/yespo-woocommerce/issues/new?template=question.md)
- **📚 Check documentation** → [yespo.io/support](https://yespo.io/support)
- **📧 Direct support** → support@yespo.io
- **🔒 Security issues** → support@yespo.io
