# Ability packs

An ability pack adds tools for a plugin to Site Switchboard. Abilities in a pack pass through the same safety layer as the built-in ones: Guard (kill switch, read-only mode, rate limits, approvals), the change history with undo, the lossless write rules (unknown arguments refused, `expected` versions, list changes) and the schema check on the tool list.

The ACF, Yoast SEO and WooCommerce integrations that ship with the plugin are packs registered through this API.

## Registering a pack

```php
add_action( 'site_switchboard_packs_init', function () {
	site_switchboard_register_pack( 'acme-forms', array(
		'api_version' => 1,
		'label'       => 'Acme Forms',
		'version'     => '1.0.0',
		'requires'    => array(
			'plugin' => array( 'acme-forms/acme-forms.php' ),
			'name'   => 'Acme Forms',
			'detect' => function () {
				return class_exists( 'Acme_Forms' );
			},
		),
		'tags'        => array( 'forms' ),
		'abilities'   => array( /* see below */ ),
	) );
} );
```

`site_switchboard_packs_init` fires once, on `init` at priority 5 or when abilities are first registered, whichever is first. `site_switchboard_register_pack()` returns `true` or a `WP_Error` and also reports a problem through `_doing_it_wrong()`. The abilities of a pack register only while its required plugin is present.

| Argument | Meaning |
| --- | --- |
| `api_version` | Version of this API. Currently `1`. |
| `label` | Name shown on the Tools screen. Required. |
| `version`, `description` | Shown under the label. |
| `requires` | `plugin`: plugin file or list of files; `name`: the plugin's name; `detect`: callable returning true when the plugin is usable. Without `detect` the pack is active when one of the plugin files is active. The Tools screen shows the state: active, installed but not active, or not installed. |
| `tags` | Tags for every ability in the pack, such as `content`, `seo`, `commerce`, `forms`, `admin`. |
| `pii` | Personal-data field names to mask in the audit log and in the change history display. |
| `skills` | Short usage guidance, returned by `get-site-info` as `pack_skills` while the pack is active. |
| `restore` | Journal handlers by object type, see Undo. |
| `abilities` | Map of ability name to definition. |

Pack ids use lowercase letters, numbers and hyphens. Ability names do the same and must start with the pack id and a hyphen (`acme-forms-list-forms`), which keeps packs from colliding. The tool name is `site-switchboard/` plus the ability name.

## Abilities

```php
'acme-forms-list-forms' => array(
	'label'       => __( 'List forms', 'acme' ),
	'description' => __( 'List the forms with their titles and status.', 'acme' ),
	'input'       => array( 'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ) ),
	'permission'  => function () { return current_user_can( 'manage_options' ); },
	'execute'     => function ( $input ) { return array( 'items' => acme_forms_list( $input ) ); },
	'risk'        => 'read',
),
```

| Key | Meaning |
| --- | --- |
| `label`, `description` | Required. Descriptions are what the agent reads, so say what the tool does and what it returns. |
| `input` | Map of argument name to JSON Schema. `required` lists the mandatory ones. The schema is checked before the tool is offered; a tool with an invalid schema is set aside and the rest are unaffected. |
| `output` | Optional output schema. |
| `permission` | Callable receiving the input. Required. Runs before the tool and decides who may use it. |
| `risk` | `read`, `write` or `destructive`. `write` is the default. |
| `always_approve` | Optional, `true` or a callable receiving the input. Asks for approval in every approval mode. See below. |
| `preview` | Optional callable receiving the input, for write and destructive abilities. Returns what the call will do, shown on its pending approval. See below. |
| `state_version` | Optional callable receiving the input, for write and destructive abilities. Returns a string describing the target object's current state. See below. |
| `execute` or `write` | Exactly one. See below. |
| `tags`, `pii` | Added to the pack's. Reads are tagged `read-only` automatically. |
| `object_type`, `versioned`, `idempotent` | See below. |
| `category` | An existing ability category slug. Defaults to Content. |

### Managed writes: `write`

Give `write` a callable that checks the input and describes the change. It returns a `WP_Error` (nothing is changed and nothing is recorded) or an array:

```php
'write' => function ( $input ) {
	$form = acme_forms_get( (int) $input['form_id'] );
	if ( ! $form ) {
		return new WP_Error( 'acme_missing', 'No such form.' );
	}
	return array(
		'id'       => (string) $form->id,
		'snapshot' => function () use ( $form ) { return acme_forms_snapshot( $form->id ); },
		'version'  => function () use ( $form ) { return acme_forms_version( $form->id ); },
		'mutate'   => function () use ( $form, $input ) {
			acme_forms_set_title( $form->id, $input['title'] );
			return array( 'id' => $form->id );
		},
	);
},
'object_type' => 'acme_form',
'versioned'   => true,
```

The plugin then runs the change in a fixed order: Guard, the `expected` version check, `snapshot`, `mutate`, `snapshot` again, the history entry, and a compact result with `change_id`, `version` and `changed_fields`.

- `id`: the object's id as a string. Required.
- `snapshot`: returns everything needed to put the object back. Required.
- `mutate`: makes the change and returns result fields, or a `WP_Error`. Required.
- `version`: returns a string that changes when the object does. With `versioned => true` the tool accepts `expected` and refuses with a `conflict` error, carrying the current version, when it no longer matches. Optional `current` returns the object's current state for that error.
- `always_approve`: on the returned description, true makes this call ask for approval in every approval mode, including trusted sessions and unattended runs, and the approver cannot grant it for a session. Use it for changes that reach outside the site, such as an email to a customer. The ability-level `always_approve` does the same for every call, or per call when it is a callable. Self-managed writes use only the ability-level key.
- `destructive`: true makes Guard ask for approval (when approvals are on) for this call. It overrides the default from `risk`.

A write that needs approval falls into a risk tier. A non-destructive call to an object with a restore handler is a low-risk edit, and the approver can approve all low-risk edits for the rest of the agent's session, up to a number of calls and a time limit. Destructive calls and `always_approve` calls are approved one at a time.

### Previews: `preview`

When a call waits for approval, the `preview` callable runs once, with the call's input, and its result is stored on the approval and shown to the approver. A short text form goes back to the agent in the approval error. The callable must only read: it runs before anyone has approved anything. Return an array with any of `title` (string), `facts` (a list of `[label, value]` pairs), `lists` (a list of `[label, [items]]`) and `code` (preformatted text), or null for no preview. An exception thrown here is caught and the approval goes ahead without a preview.

### Binding an approval to the object: `state_version`

An approval covers the object as the approver saw it. When a call waits for approval, the `state_version` callable runs with the call's input and its result is stored on the approval; when the agent repeats the call, it runs again, and if the result differs the approval lapses and the agent has to ask again. Return whatever would make the approved change mean something else, such as an order's status and refunded total or a product's prices, or an empty string for no binding. It must only read. Other plugins' abilities can do the same through the `site_switchboard_approval_state_version` filter, which gets the version, the ability name and the input.

A write that has no restore handler for its `object_type` (the types `post` and `option` are built in) is accepted but marked "No undo" on the Tools screen and treated as destructive by Guard.

### Self-managed writes: `execute`

A write given as `execute` still passes Guard before it runs and still refuses unknown arguments. Record the change yourself:

```php
$change_id = site_switchboard_record_change( 'site-switchboard/acme-forms-purge', 'acme_form', (string) $id, $before, null );
```

Without a recorded change and a restore handler there is no undo. Prefer `write`.

### Argument rules

Every non-read ability refuses arguments it did not declare and says which ones it accepts. Use the list helpers' shape (`add`, `remove`, `set`) for list-valued fields, and require `confirm_replace` before a `set` drops existing items.

## Undo

```php
'restore' => array(
	'acme_form' => array(
		'restore'  => function ( $object_id, $before, $after, $change ) { /* put it back */ return true; },
		'snapshot' => function ( $object_id, $change ) { return acme_forms_snapshot( (int) $object_id ); },
	),
),
```

`restore` returns true once the object is back to `$before`. The optional `snapshot` returns the object's current state in the shape `snapshot` recorded; when it differs from the recorded `$after`, undo is refused as "changed since" unless the owner forces it. Object type names use lowercase letters, numbers, hyphens and underscores, and each type belongs to one pack.

## Personal data

Fields named in `pii` are masked wherever they appear, at any depth, in audit entries and in the change history display. A leading underscore and letter case are ignored (`billing_email` also masks `_Billing_Email`). The history keeps the real snapshot, because undo needs it; keep personal data out of snapshots where you can.

## Tags and profiles

`site_switchboard_get_pack_tags()` returns the tags of every pack ability, keyed by full ability name. The `site_switchboard_pack_ability_tags` filter adjusts the map. Connection profiles use these tags to build presets.

## Third-party packs

Tools from a pack that does not ship with the plugin are held until the site owner enables them on the Tools screen, like any other new tool from another plugin.

## Stability

`api_version` 1 is stable. Within version 1 these will not change: the function names and arguments above, the `site_switchboard_packs_init` action, the definition keys and their meaning, and the shape a `write` callable returns. New optional keys and new filters can appear in any release. A change that breaks any of the above ships as a new `api_version`, and the previous version keeps working for at least two releases after that.

### API changelog

- 1: first release. `site_switchboard_register_pack()`, `site_switchboard_get_pack_tags()`, `site_switchboard_record_change()`, `site_switchboard_packs_init`, `site_switchboard_pack_ability_tags`.
