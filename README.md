## DreamFactory System Service

> **Note:** This repository contains the system code of the DreamFactory platform. If you want the full DreamFactory platform, visit the main [DreamFactory repository](https://github.com/dreamfactorysoftware/dreamfactory).


## Overview

DreamFactory is a secure, self-hosted enterprise data access platform that provides governed API access to any data source, connecting enterprise applications and on-prem LLMs with role-based access and identity passthrough.

## Documentation

Documentation for the platform can be found on the [DreamFactory wiki](http://wiki.dreamfactory.com).

## Installation

For more information, see the [full platform repository](https://github.com/dreamfactorysoftware/dreamfactory).


Edit your project’s composer.json to require the following package.

	“require”:{
		"dreamfactory/df-system": "~0.1.0"
	}

## Links for keys

An administrator can hand an API key to a colleague with a link that shows it once and then ends:

	POST   /api/v2/system/key_link            {"app_id": 12, "valid_for": "24h"}   makes a link: id, token, expires_at
	GET    /api/v2/system/key_link?app_id=12                                       the links of a key and their state
	DELETE /api/v2/system/key_link/{id}                                            ends a link
	POST   /api/v2/system/key_link/open       {"token": "..."}                     gives the key, once, without a session

`valid_for` is `1h`, `24h` (default) or `7d`. A link is for the key it was made for: once that key is replaced, deleted or switched off, the link says so instead. To turn making and opening links off, set `DF_KEY_LINKS=false` in `.env`, or send `{"value": "off"}` with `PATCH /api/v2/system/server_setting/key_links`.

With `"mail_to": [3]` the link also goes by e-mail to these contacts (`system/contact`), and `POST /api/v2/system/key_link/{id}/mail` sends it to one more. The e-mail has the link, never the key. With `"show": ["rows", "file"]` the page of the link also has a few rows as the key gets them and an OpenAPI file; whoever opens the link sees them.

Reading some databases costs money each time, such as Snowflake, BigQuery or Databricks. Of these the page names tables and columns and shows no rows, until an administrator switches it on for the API:

	GET   /api/v2/system/charged_rows          the APIs this is about, and whether their rows are shown
	PATCH /api/v2/system/charged_rows/{id}     {"show_rows": true, "acknowledged_cost": true}   on
	PATCH /api/v2/system/charged_rows/{id}     {"show_rows": false}                              off

Who switched it and when is kept, and is in the change log. Which databases these are is in `Components/ChargedApis`; a host that is a lookup or an address of your own is not recognised. The daily tries never read them.

`POST /api/v2/system/key_replace` ends the key of an app at once and makes a link for the new one.

## Trying the rules every day

	PATCH /api/v2/system/server_setting/daily_tries   {"value": "06:00"}   off (default), 02:00, 04:00, 06:00 or 22:00
	GET   /api/v2/system/rule_try                                         the last run, or that of a ?day=

Once a day the server then calls itself with every key: one table the role allows and up to two it does not, one record at a time and only by GET. The result says where the answer was not the one the role stands for. The calls are left out of the statistics; a call that is allowed counts against the rate limits of its key. It needs the scheduler, and an address at which the server reaches itself (`DF_INTERNAL_URL`, see df-core). `DF_DAILY_TRIES` in `.env` sets the same.

## Feedback and Contributions

* Feedback is welcome in the form of pull requests and/or issues.
* Contributions should generally follow the strategy outlined in ["Contributing to a project"](https://help.github.com/articles/fork-a-repo#contributing-to-a-project)
* All pull requests must be in a ["git flow"](https://github.com/nvie/gitflow) feature branch and formatted as [PSR-2 compliant](http://www.php-fig.org/psr/psr-2/) to be considered.

### License

The DreamFactory core is open-sourced software available for use under the [Apache Version 2.0 license](http://www.apache.org/licenses/LICENSE-2.0).
