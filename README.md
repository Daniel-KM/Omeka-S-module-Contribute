Contribute (module for Omeka S)
===============================

> __New versions of this module and support for Omeka S version 3.0 and above
> are available on [GitLab], which seems to respect users and privacy better
> than the previous repository.__

[Contribute] is a module for [Omeka S] that allows visitors to add, edit,
complete or translate metadata of the resources without access to the admin
board.

Access to the contribute and to the edit page may be controlled by a token, that
you can send to your users, or to users only (in particular guest users), or to
anybody.

The three main differences with module [Collecting] is, first, the fact that
this module uses standard resource templates, so you don't need to create
specific forms, second, the possibility to complete or to revise an existing
document, for example to ask visitor to fix spelling mistakes or to identify
subjects, third, to define precise rights on who can contribute or not, via
role, authentication, settings, etc.

This module can be used for institutional repositories too, so students can
deposit their works and theses, like the thousands ones in [Dante] of
Université de Toulouse.


Installation
------------

### Module


See general end user documentation for [installing a module].

The module [Common] must be installed first.

The module uses the module [Advanced Resource Template] in order to manage the
forms and the properties that the users can edit or fill, so it should be
installed first.

If you want to open contribution only to authenticated users, it is recommended
to install the module [Guest] and [Blocks Disposition] (unless you edit theme).

If you want to open contribution to any visitor, install the module [SpamGuard]
first: it is the only anti-spam protection of the anonymous contributions (see
below).

* From the zip

Download the last release [Contribute.zip] from the list of releases (the
master does not contain the dependency), and uncompress it in the `modules`
directory.

* From the source and for development

If the module was installed from the source, rename the name of the folder of
the module to `Contribute`.

### Upgrade from module Correction

The upgrade from the module Correction was removed in version 3.4.24. If needed,
install version 3.4.23 then upgrade the module.

* For test

The module includes a comprehensive test suite with unit and functional tests.
Run them from the root of Omeka:

```sh
vendor/bin/phpunit -c modules/Contribute/phpunit.xml --testdox
```


Usage
-----

To be contributed or completed, a resource must have a template and be allowed.

There are two ways to allow users to contribute: globally or by template.

- global mode:
  When the mode is global, the options in main settings will be checked for all
  templates. Use this mode when there is only one template used for contribution
  or when contributors can contribute via all templates.
- by template mode:
  When the mode is by template, the options should be set in each template. It
  allows, for example, to limit contribution to one or some templates to some
  users, for example a template "Thesis" for student authenticated by some sso
  rules or for some mails, and a template "Master" for other students. So use
  this mode when rights are complex or for a better ux for users and to skip the
  first step where the user choose the templates.

If you choose the global mode, the following options should be set in main
settings. If you choose the mode by template, they should be filled in each
templates used for contribution.

- Configure the main settings, in particular the contribution modes.
- Configure the resource templates to select the properties to be edited or
  filled. Note: If a property has no value, it can't be edited, even if the
  property is marked editable. To allow to add a value, choose "fillable". To
  allow only one value, set the maximum number of values to 1.
- To allow to contribute a file, you should define a template for files and set
  it in the parameters of the main template.
- The name and the email of a contributor without account nor token can be
  hidden, optional or required, globally or by template. By default, the email
  is required and the name is optional. The email is used to contact the
  contributor and is checked by the module SpamGuard.
- The acceptation of the conditions (step and message) can be set globally or
  by template. When there is only one template available for the user, its
  settings are used for the first step too.
- If the contribute mode requires token:
  - Create one or more tokens for the resources you want to edit via the link in
    the sidebar of a resource or the bulk process dropdown at the top of the
    resource browse pages.
  - Send emails to your users with the tokens, so they can edit or complete
    metadata of the resources.
- Else a link is displayed on the item page if enabled in the theme or via the
  module Blocks Disposition.
- After submission, the admin can go to the resource page of the edited items
  and apply changes, or decline them. A page lists all contributions too.
  Contribution can be marked as undertaken and validated and token can be made
  expired.

### Anonymous contributions and spam

With the mode "open", any visitor can submit a contribution without being
identified, so the form is exposed to bots.

The module has no anti-spam engine of its own: install and enable the module
[SpamGuard]. Its checks (dnsbl, banned ips, keywords, count of urls, mx records
of the domain of the email…) are then applied automatically to the anonymous
submissions, when adding and when editing. A submission detected as spam is
refused and is not stored, and the reason is logged.

**Without SpamGuard, no check is done at all.** The install and each upgrade
display a reminder when the mode "open" is enabled.

The contributions of identified users and the ones done with a token are never
checked: the identification is the protection.

### Files of the contributions

The files attached to a contribution are stored in `files/contribution`, that is
outside of the public directories: a contribution is not validated yet, so its
files must not be reachable by their url.

The directory is protected by a `.htaccess` denying any direct web access, added
at install and checked again at each upgrade, so a file lost during a backup or
a deployment is restored. An existing `.htaccess` is never overwritten.

The files are streamed by the module itself, and only for an identified user:
the api checks that the contribution belongs to the user, or that the user is an
admin, and the requested file must belong to the contribution.

**This protection is for Apache only.** With Nginx, add an equivalent rule in
the config of the server: the module cannot write it.

The module never removes a file, neither in `files/contribution` nor in
`files/original`. The files of a removed contribution and the files that are
no more attached to a contribution are kept in place: they may be needed to
recover another contribution.

A background job checks the files and repairs them. The upgrade to version
3.4.43 runs only the check and fills the index of the files. When the check
finds files to repair or media to create, the button "Repair the files" is
displayed in the page of the contributions for the administrators. When no
check was done, the button "Check the files" is displayed instead. The tasks
are available via the module [Easy Admin] too ("Contribute: Files of the
contributions"):

- **Check**: nothing is modified. The job checks that each file of each
  contribution exists and is the uploaded one (hash), that each file of a
  validated contribution is a media of its item, that the original file of each
  media exists and is the ingested one, and lists the files shared by several
  contributions, the files whose content does not match their contribution
  (number of pages, creator, title, with the commands `pdfinfo` and `pdftotext`
  of the package poppler-utils) and the orphan files. When a media of the item
  matches the contribution, the other files are listed as published as a
  reworked file (renamed, converted, with a cover…) or as attachments, and a
  missing attachment as removed after the publication.
- **Repair**: the missing files are restored by a copy of an identical file
  (same hash) found in `files/contribution`, `files/contribution_trash` or
  `files/original`; the source is kept. Without recorded hash, a missing file
  is restored only when a single file matches its date and its extension and
  when its content matches the contribution; the other candidates are listed.
  The index of the files is filled.
- **Repair and create media**: the media of a validated contribution whose item
  has no media are created too. With several files, only the file whose content
  matches the contribution is published, not the attachments (authorizations,
  forms…). A media created from a single file whose content cannot be checked
  is private.

The orphan files of `files/contribution` can be moved to
`files/contribution_trash` with the argument `trash_orphans` of the job. The
trash is never purged: check and remove the files manually.

The report of each job is written in `files/contribution_report`, protected the
same way, with the category of each issue, the contribution, the item, the
media and the files. When the module [Spreadsheet] is active, the report is
written by it and displayed as a table, linked in the logs of the job.

A file stored by a contribution cannot be attached to another contribution via
the form, and a file modified after its upload is refused at the validation.

### Conversion from module Collecting

The forms and the submissions of the module [Collecting] can be converted, via
a checkbox in the main settings or via the task of module [Easy Admin]. The
option is displayed only when the tables of Collecting exist, even if the
module is inactive. It is recommended to upgrade Collecting to version 1.13.0
or later first.

- Each distinct form becomes a contributive resource template, with the
  properties, the labels, the requirements and the data types of the prompts.
  The identical forms, for example the same form for each site, share one
  template. When a form has a file, the template "Contribution File" is used
  for the files.
- Each submission becomes a validated contribution attached to the existing
  item, with the values of the item, the name and the email of the depositor
  and the date of the submission.
- The items are not modified: the private items stay private. The list of the
  private items not reviewed is displayed and logged with a link, so they can
  be checked and made public if needed.
- The main settings of Contribute that are empty are filled with the site
  settings of Collecting: the modes (open, or limited to the roles of
  Collecting), the emails to notify and the message displayed after a
  submission.
- The page blocks of Collecting are replaced by the block "Contribute: Add
  link", that links to the form of the converted template.

The conversion can be run again: the converted forms reuse their template, the
items that have already a contribution are skipped and the settings already
filled are kept. The supplementary inputs, that are not stored in the item, the
item set and the anonymity of the forms are not converted. At the end, check
the main settings, the converted templates and the pages before uninstalling
the module Collecting.

### Page block

The page block "Contribute: Add link" displays a link to the form to add a
contribution, for a specific template or for any contributive one. A visitor
who cannot contribute gets a link to log in.

### Thesaurus

A property whose data type is a thesaurus (module [Thesaurus]) is displayed in
the contribution form as a hierarchical select, indented to show the levels, and
searchable when the list is long.

A theme that overrides the contribution form should copy the file
`contribute/site/contribution/form-input-thesaurus.phtml` too.


TODO
----

- [x] Reintegrate features for corrections in version 3.3.0.18+.
- [ ] Store the site in the contribution.
- [ ] Store the ip and some data to check anonymous contribution (see module Contact Us).
- [x] Make the token optional (allow anybody to edit; review all rights).
- [ ] Manage the fillable fields with a language, so it will simplify validation of translation (use advanced resource template).
- [ ] Finalize value resources.
- [ ] Finalize select for resources (dynamic api query via chosen-select).
- [x] Create an admin browse page with all contributes.
- [ ] Remove the fallback contribution settings to simplify config and move all settings to advanced resource template.
- [ ] Check process when the resource template is updated (required, max values, editable, fillable…).
- [ ] Remove requirement for Advanced Resource Template: only list of editable and fillable properties may be needed (or make them all editable/fillable).
- [ ] Remove the "@" in internal proposition values.
- [ ] Add the elements via the form, not only via view.
- [ ] Add resource via token (only edition currently).
- [ ] Clarify add/edition resource for correction.
- [ ] Dynamic select for resource (without custom vocab).
- [ ] Add pagination in guest contribution list.
- [ ] Require only on submit for new contribution?
- [ ] Improve lang management.
- [ ] Allow to create subresource in the main form (author). Require check.
- [ ] Manage value annotations.
- [ ] Include all fields as form elements (included laminas collections of elements).
- [ ] Allow to edit item and media together.
- [x] Use a three state (true, false, null) for validated/not-validated/undefined.


Warning
-------

Use it at your own risk.

It’s always recommended to backup your files and your databases and to check
your archives regularly so you can roll back if needed.


Troubleshooting
---------------

See online issues on the [module issues] page on GitLab.


License
-------

This module is published under the [CeCILL v2.1] license, compatible with
[GNU/GPL] and approved by [FSF] and [OSI].

This software is governed by the CeCILL license under French law and abiding by
the rules of distribution of free software. You can use, modify and/ or
redistribute the software under the terms of the CeCILL license as circulated by
CEA, CNRS and INRIA at the following URL "http://www.cecill.info".

As a counterpart to the access to the source code and rights to copy, modify and
redistribute granted by the license, users are provided only with a limited
warranty and the software’s author, the holder of the economic rights, and the
successive licensors have only limited liability.

In this respect, the user’s attention is drawn to the risks associated with
loading, using, modifying and/or developing or reproducing the software by the
user in light of its specific status of free software, that may mean that it is
complicated to manipulate, and that also therefore means that it is reserved for
developers and experienced professionals having in-depth computer knowledge.
Users are therefore encouraged to load and test the software’s suitability as
regards their requirements in conditions enabling the security of their systems
and/or data to be ensured and, more generally, to use and operate it in the same
conditions as regards security.

The fact that you are presently reading this means that you have had knowledge
of the CeCILL license and that you accept its terms.


Copyright
---------

* Copyright Daniel Berthereau, 2019-2026 (see [Daniel-KM] on GitLab)

First version of this module was done for [Université de Paris-Saclay].
Improvements were done for [Enssib] and for the site used to do the deposit and
the digital archiving of student works ([Dante]) of the [Université de Toulouse Jean-Jaurès].


[Omeka S]: https://omeka.org/s
[Contribute]: https://gitlab.com/Daniel-KM/Omeka-S-module-Contribute
[Collecting]: https://omeka.org/s/modules/Collecting
[Advanced Resource Template]: https://gitlab.com/Daniel-KM/Omeka-S-module-AdvancedResourceTemplate
[Blocks Disposition]: https://gitlab.com/Daniel-KM/Omeka-S-module-BlocksDisposition
[Common]: https://gitlab.com/Daniel-KM/Omeka-S-module-Common
[Easy Admin]: https://gitlab.com/Daniel-KM/Omeka-S-module-EasyAdmin
[Guest]: https://gitlab.com/Daniel-KM/Omeka-S-module-Guest
[SpamGuard]: https://gitlab.com/Daniel-KM/Omeka-S-module-SpamGuard
[Spreadsheet]: https://gitlab.com/Daniel-KM/Omeka-S-module-Spreadsheet
[Thesaurus]: https://gitlab.com/Daniel-KM/Omeka-S-module-Thesaurus
[Contribute.zip]: https://gitlab.com/Daniel-KM/Omeka-S-module-Contribute/-/releases
[installing a module]: https://omeka.org/s/docs/user-manual/modules/#installing-modules
[module issues]: https://gitlab.com/Daniel-KM/Omeka-S-module-Contribute/-/work_items
[CeCILL v2.1]: https://www.cecill.info/licences/Licence_CeCILL_V2.1-en.html
[GNU/GPL]: https://www.gnu.org/licenses/gpl-3.0.html
[FSF]: https://www.fsf.org
[OSI]: http://opensource.org
[Université de Paris-Saclay]: https://www.universite-paris-saclay.fr
[Enssib]: https://www.enssib.fr
[Dante]: https://dante.univ-tlse2.fr
[Université de Toulouse Jean-Jaurès]: https://www.univ-tlse2.fr
[GitLab]: https://gitlab.com/Daniel-KM
[Daniel-KM]: https://gitlab.com/Daniel-KM "Daniel Berthereau"
