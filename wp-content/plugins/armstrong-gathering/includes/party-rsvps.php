<?php
function at_gathering_form_values() {
	$token = sanitize_key( wp_unslash( $_GET['at_form'] ?? '' ) );
	if ( $token ) {
		$values = get_transient( 'at_gathering_form_' . $token );
		delete_transient( 'at_gathering_form_' . $token );
		return is_array( $values ) ? $values : array();
	}

	$draft_token = sanitize_key( wp_unslash( $_GET['at_rsvp_draft'] ?? '' ) );
	if ( ! $draft_token ) {
		return array();
	}
	$values = get_transient( 'at_gathering_rsvp_draft_' . $draft_token );
	if ( is_user_logged_in() && $values ) {
		delete_transient( 'at_gathering_rsvp_draft_' . $draft_token );
	}
	return is_array( $values ) ? $values : array();
}

function at_gathering_party_choices_authorized() {
	if ( current_user_can( 'manage_options' ) ) {
		return true;
	}
	$user = wp_get_current_user();
	$guest = $user->exists() ? at_gathering_roster_guest_by_user( $user->ID ) : null;
	return $guest && 'claimed' === $guest->claim_state;
}

function at_gathering_party_roster_choices() {
	if ( ! at_gathering_party_choices_authorized() ) {
		return array();
	}
	return at_gathering_roster_choices();
}

function at_gathering_party_roster_choices_endpoint() {
	if ( ! is_user_logged_in() || ! at_gathering_party_choices_authorized() || ! check_ajax_referer( 'at_party_roster_choices', 'nonce', false ) ) {
		wp_send_json_error( array( 'message' => 'Sign in with a claimed guest account to view party choices.' ), 403 );
	}
	$choices = array_map(
		static function ( $guest ) {
			return array( 'id' => (int) $guest->id, 'display_name' => (string) $guest->display_name );
		},
		at_gathering_party_roster_choices()
	);
	wp_send_json_success( $choices );
}

/** Queue a host-reviewed invitation and reserve the unclaimed guest to this party. */
function at_gathering_request_party_invitation_endpoint() {
	global $wpdb;
	if ( ! is_user_logged_in() || ! at_gathering_party_choices_authorized() || ! check_ajax_referer( 'at_party_invitation', 'nonce', false ) ) {
		wp_send_json_error( array( 'message' => 'Please sign in with a claimed guest account and try again.' ), 403 );
	}
	if ( ! at_gathering_signups_open() ) {
		wp_send_json_error( array( 'message' => 'Signups are closed. You can still add guests from the list.' ), 403 );
	}
	$name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
	$email = at_gathering_normalize_email( sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ) );
	if ( '' === $name || ! is_email( $email ) ) {
		wp_send_json_error( array( 'message' => 'Enter their name and a valid email address.' ), 400 );
	}
	$user = wp_get_current_user();
	$existing = at_gathering_roster_guest_by_email( $email );
	if ( $existing ) {
		$assignment = at_gathering_party_assignment_for_guest( (int) $existing->id );
		if ( $assignment && (int) $assignment->rsvp_user_id === (int) $user->ID && in_array( $existing->claim_state, array( 'requested', 'invited' ), true ) ) {
			wp_send_json_success(
				array(
					'guest' => array( 'id' => (int) $existing->id, 'name' => (string) $existing->display_name, 'state' => (string) $existing->claim_state ),
					'reused' => true,
				)
			);
		}
		wp_send_json_error( array( 'message' => 'We couldn’t add someone with that email. They may already be invited or attached to another RSVP. If they can sign in, look for them in the list; otherwise ask the hosts to help.' ), 409 );
	}
	if ( ! function_exists( 'at_gathering_invitation_rate_limited' ) || at_gathering_invitation_rate_limited( $email ) ) {
		wp_send_json_error( array( 'message' => 'Too many invite requests have been sent. Please try again later or ask the hosts to help.' ), 429 );
	}
	$queued = at_gathering_notify_admins_of_invitation_request( $email, '', false, $name );
	if ( ! $queued ) {
		wp_send_json_error( array( 'message' => 'We couldn’t request that invitation right now. Please try again or ask the hosts to help.' ), 503 );
	}
	$guest = at_gathering_roster_guest_by_email( $email );
	if ( ! $guest || 'requested' !== $guest->claim_state ) {
		wp_send_json_error( array( 'message' => 'We couldn’t request that invitation right now. Please ask the hosts to help.' ), 503 );
	}
	$assigned = at_gathering_transaction(
		static function () use ( $wpdb, $guest, $user ) {
			$assignment = at_gathering_party_assignment_for_guest( (int) $guest->id );
			if ( $assignment ) {
				return new WP_Error( 'at_party_invite_conflict', 'This guest is already assigned to another party.' );
			}
			$inserted = $wpdb->insert(
				at_gathering_assignments_table(),
				array( 'rsvp_user_id' => (int) $user->ID, 'guest_id' => (int) $guest->id, 'is_owner' => 0, 'created_at' => current_time( 'mysql', true ) ),
				array( '%d', '%d', '%d', '%s' )
			);
			return 1 === $inserted ? true : new WP_Error( 'at_party_invite_conflict', 'This guest could not be reserved for your party.' );
		}
	);
	if ( is_wp_error( $assigned ) ) {
		wp_send_json_error( array( 'message' => 'We couldn’t add someone with that email. They may already be invited or attached to another RSVP. If they can sign in, look for them in the list; otherwise ask the hosts to help.' ), 409 );
	}
	wp_send_json_success(
		array(
			'guest' => array( 'id' => (int) $guest->id, 'name' => (string) $guest->display_name, 'state' => 'requested' ),
			'reused' => false,
		)
	);
}

/** Let a claimed guest remove only their own non-owner assignment. */
function at_gathering_leave_party_endpoint() {
	global $wpdb;
	if ( ! is_user_logged_in() || ! check_ajax_referer( 'at_leave_party', 'nonce', false ) ) {
		wp_send_json_error( array( 'message' => 'Please refresh the page and try again.' ), 403 );
	}
	$user = wp_get_current_user();
	$guest = at_gathering_roster_guest_by_user( $user->ID );
	if ( ! $guest || at_gathering_get_rsvp( $user->ID ) ) {
		wp_send_json_error( array( 'message' => 'This party assignment can’t be changed here.' ), 409 );
	}
	$result = at_gathering_transaction(
		static function () use ( $wpdb, $guest, $user ) {
			$table = at_gathering_assignments_table();
			$assignment = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE guest_id = %d LIMIT 1 FOR UPDATE", (int) $guest->id ) );
			if ( ! $assignment || (int) $assignment->is_owner || (int) $assignment->rsvp_user_id === (int) $user->ID ) {
				return new WP_Error( 'at_party_assignment_unavailable', 'This party assignment can’t be changed here.' );
			}
			return 1 === $wpdb->delete( $table, array( 'guest_id' => (int) $guest->id, 'rsvp_user_id' => (int) $assignment->rsvp_user_id, 'is_owner' => 0 ), array( '%d', '%d', '%d' ) ) ? true : new WP_Error( 'at_party_assignment_unavailable', 'This party assignment could not be removed.' );
		}
	);
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => 'We couldn’t remove you from that party. Please refresh and try again.' ), 409 );
	}
	wp_send_json_success( array( 'message' => 'You’ve been removed from that party.' ) );
}

function at_gathering_admin_update_party() {
	$user_id = absint( $_POST['at_rsvp_user_id'] ?? 0 );
	if ( ! current_user_can( 'manage_options' ) || ! $user_id || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['at_party_update_nonce'] ?? '' ) ), 'at_party_update_' . $user_id ) ) {
		wp_die( 'Sorry, that party could not be updated.' );
	}
	$owner = at_gathering_roster_guest_by_user( $user_id );
	if ( ! $owner ) {
		wp_die( 'That RSVP owner is not linked to a guest roster entry.' );
	}
	$guest_ids = array_values( array_unique( array_map( 'absint', (array) wp_unslash( $_POST['at_party_guest_ids'] ?? array() ) ) ) );
	$guest_ids[] = (int) $owner->id;
	$result = at_gathering_host_move_party_assignments( $user_id, $guest_ids );
	$state = is_wp_error( $result ) ? 'error' : 'updated';
	wp_safe_redirect( admin_url( 'admin.php?page=at-gathering&at_party=' . $state ) );
	exit;
}

function at_gathering_admin_link_legacy_owner() {
	$user_id = absint( $_POST['at_legacy_user_id'] ?? 0 );
	$guest_id = absint( $_POST['at_legacy_guest_id'] ?? 0 );
	$email = sanitize_email( wp_unslash( $_POST['at_legacy_confirmed_email'] ?? '' ) );
	if ( ! current_user_can( 'manage_options' ) || ! $user_id || ! $guest_id || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['at_legacy_owner_nonce'] ?? '' ) ), 'at_legacy_owner_' . $user_id ) ) {
		wp_die( 'Sorry, that legacy RSVP owner could not be linked.' );
	}
	$result = at_gathering_link_legacy_rsvp_owner( $user_id, $guest_id, $email );
	$state = is_wp_error( $result ) ? 'error' : 'saved';
	wp_safe_redirect( admin_url( 'admin.php?page=at-gathering&at_legacy_owner=' . $state ) );
	exit;
}

/** Host-only atomic correction: move unowned adults from their current party. */
function at_gathering_host_move_party_assignments( $target_user_id, $guest_ids ) {
	global $wpdb;
	$target_user_id = absint( $target_user_id );
	$guest_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $guest_ids ) ) ) );
	$owner = at_gathering_roster_guest_by_user( $target_user_id );
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'at_host_required', 'A host must correct party assignments.' );
	}
	if ( ! $owner || ! in_array( (int) $owner->id, $guest_ids, true ) ) {
		return new WP_Error( 'at_party_owner_required', 'The target RSVP owner must remain assigned to their own party.' );
	}
	return at_gathering_transaction(
		function () use ( $wpdb, $target_user_id, $guest_ids ) {
			$table = at_gathering_assignments_table();
			$conflicts = array();
			foreach ( $guest_ids as $guest_id ) {
				$guest = at_gathering_roster_guest( $guest_id );
				if ( ! $guest || 'claimed' !== $guest->claim_state ) {
					return new WP_Error( 'at_roster_guest_not_found', 'A selected adult is no longer available.' );
				}
				if ( at_gathering_party_guest_has_other_rsvp( $guest_id, $target_user_id ) ) {
					return new WP_Error( 'at_party_assignment_conflict', 'An RSVP owner must stay assigned to their own party.', array( 'guest_id' => $guest_id ) );
				}
				$assignment = at_gathering_party_assignment_for_guest( $guest_id );
				if ( $assignment && (int) $assignment->rsvp_user_id !== $target_user_id ) {
					if ( (int) $assignment->is_owner ) {
						return new WP_Error( 'at_party_assignment_conflict', 'An RSVP owner must have their own RSVP removed before they can be assigned to another party.', array( 'guest_id' => $guest_id ) );
					}
					$conflicts[] = $guest_id;
				}
			}
			foreach ( $conflicts as $guest_id ) {
				if ( false === $wpdb->delete( $table, array( 'guest_id' => $guest_id ), array( '%d' ) ) ) {
					return new WP_Error( 'at_party_assignment_write_failed', 'An adult could not be moved from the previous party.' );
				}
			}
			if ( false === $wpdb->delete( $table, array( 'rsvp_user_id' => $target_user_id ), array( '%d' ) ) ) {
				return new WP_Error( 'at_party_assignment_write_failed', 'The current party assignments could not be replaced.' );
			}
			foreach ( $guest_ids as $guest_id ) {
				$inserted = $wpdb->insert( $table, array( 'rsvp_user_id' => $target_user_id, 'guest_id' => $guest_id, 'is_owner' => (int) at_gathering_roster_guest_by_user( $target_user_id )->id === $guest_id ? 1 : 0, 'created_at' => current_time( 'mysql', true ) ), array( '%d', '%d', '%d', '%s' ) );
				if ( false === $inserted ) {
					return new WP_Error( 'at_party_assignment_conflict', 'The host correction conflicted with another party update.', array( 'guest_id' => $guest_id ) );
				}
			}
			return true;
		}
	);
}

function at_gathering_redirect_error( $return, $message, $values = array() ) {
	$args = array( 'at_rsvp' => 'error', 'at_message' => $message );
	if ( $values ) {
		$token = strtolower( wp_generate_password( 20, false, false ) );
		set_transient( 'at_gathering_form_' . $token, $values, 10 * MINUTE_IN_SECONDS );
		$args['at_form'] = $token;
	}
	wp_safe_redirect( add_query_arg( $args, $return ) );
	exit;
}

function at_gathering_rsvp_signin() {
	$return = home_url( '/rsvp/' );
	$logged_in = is_user_logged_in();
	if ( ! $logged_in ) {
		at_gathering_require_open_signups();
	}
	if ( ! $logged_in && ( ! isset( $_POST['at_rsvp_signin_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['at_rsvp_signin_nonce'] ) ), 'at_rsvp_signin' ) ) ) {
		wp_die( 'Sorry, we could not save your RSVP draft.' );
	}

	$status = sanitize_key( wp_unslash( $_POST['at_status'] ?? 'yes' ) );
	if ( ! in_array( $status, array( 'yes', 'maybe', 'no' ), true ) ) {
		$status = 'yes';
	}
	$children_count = 'no' === $status ? 0 : max( 0, min( 12, absint( $_POST['at_children_count'] ?? 0 ) ) );
	$submitted_amounts = (array) wp_unslash( $_POST['at_food_amounts'] ?? array() );
	$submitted_offers  = (array) wp_unslash( $_POST['at_food_offers'] ?? array() );
	$food_amounts = array();
	foreach ( at_gathering_foods() as $food ) {
		$amount = min( 9999, absint( $submitted_amounts[ md5( $food ) ] ?? 0 ) );
		if ( ! empty( $submitted_offers[ md5( $food ) ] ) ) {
			$amount = max( 1, $amount );
		}
		if ( $amount > 0 ) {
			$food_amounts[ $food ] = $amount;
		}
	}
	$dietary = sanitize_textarea_field( wp_unslash( $_POST['at_dietary'] ?? '' ) );
	$custom_food = sanitize_text_field( wp_unslash( $_POST['at_custom_food'] ?? '' ) );
	$custom_food_amount = min( 9999, absint( $_POST['at_custom_food_amount'] ?? 0 ) );
	$notes = sanitize_textarea_field( wp_unslash( $_POST['at_notes'] ?? '' ) );
	$party_guest_ids = array_values( array_unique( array_map( 'absint', (array) wp_unslash( $_POST['at_party_guest_ids'] ?? array() ) ) ) );
	$touched = ! empty( $_POST['_at_rsvp_touched'] ) || 'yes' !== $status || 0 !== $children_count || ! empty( $party_guest_ids ) || '' !== $dietary || ! empty( $food_amounts ) || '' !== $custom_food || 0 < $custom_food_amount || '' !== $notes;
	$values = array(
		'status'            => $status,
		'children_count'    => $children_count,
		'party_guest_ids'   => $party_guest_ids,
		'dietary'           => $dietary,
		'food_amounts'      => $food_amounts,
		'custom_food'       => $custom_food,
		'custom_food_amount' => $custom_food_amount,
		'notes'             => $notes,
		'_at_rsvp_handoff' => 1,
		'_at_rsvp_touched' => $touched ? 1 : 0,
	);

	if ( $touched ) {
		$token = strtolower( wp_generate_password( 32, false, false ) );
		set_transient( 'at_gathering_rsvp_draft_' . $token, $values, 15 * MINUTE_IN_SECONDS );
		$return = add_query_arg( 'at_rsvp_draft', $token, $return );
	}
	wp_safe_redirect( $logged_in ? $return : wp_login_url( $return ) );
	exit;
}

function at_gathering_get_rsvp( $user_id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . at_gathering_table() . ' WHERE user_id = %d', absint( $user_id ) ) );
}

function at_gathering_rsvp_shortcode() {
	$user = wp_get_current_user();
	$linked_guest = $user->exists() ? at_gathering_roster_guest_by_user( $user->ID ) : null;
	if ( ! at_gathering_signups_open() && ( ! $linked_guest || 'claimed' !== $linked_guest->claim_state ) ) {
		return at_gathering_closed_signup_notice();
	}
	if ( ! $user->exists() ) {
		ob_start();
		?>
		<div class="at-rsvp-app at-signup-app">
			<?php if ( 'requested' === sanitize_key( wp_unslash( $_GET['at_setup_result'] ?? '' ) ) ) : ?>
				<div class="at-success" role="status">Thanks, we’ve received your request. If you don’t get an email straight away, we’ll send you one soon.</div>
			<?php endif; ?>
			<form class="at-signup-form at-rsvp-form" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<div class="at-rsvp-intro"><h2>Continue to your RSVP</h2><p>Enter the email address on your invitation and we’ll send a secure link to continue.</p></div>
				<input type="hidden" name="action" value="at_rsvp_request_link"><?php wp_nonce_field( 'at_rsvp_request_link', 'at_rsvp_request_nonce' ); ?>
				<label class="at-spam-trap" aria-hidden="true">Leave this field empty<input type="text" name="at_website" value="" tabindex="-1" autocomplete="off"></label>
				<p class="at-form-login-note">Already have an account? <a href="<?php echo esc_url( wp_login_url( home_url( '/rsvp/' ) ) ); ?>">Sign in</a>.</p>
				<label>Email<input type="email" name="at_email" autocomplete="email" required></label>
				<p class="at-form-actions"><button class="at-button" type="submit">Email me a link</button></p>
			</form>
		</div>
		<?php
		return ob_get_clean();
	}
	$rsvp    = $user->exists() ? at_gathering_get_rsvp( $user->ID ) : null;
	$foods             = at_gathering_foods();
	$counts            = at_gathering_food_counts();
	$goals             = at_gathering_food_goals();
	$units             = at_gathering_food_units();
	$unit_plurals      = at_gathering_food_unit_plurals();
	$food_contributors = at_gathering_food_contributors();
	$custom_food_counts = at_gathering_custom_food_counts( $foods );
	$food_amounts      = $rsvp ? at_gathering_rsvp_food_amounts( $rsvp ) : array();
	$values            = at_gathering_form_values();
	// A saved RSVP is authoritative; only restore a handoff for accounts without one.
	if ( $rsvp && ! empty( $values['_at_rsvp_handoff'] ) ) {
		$values = array();
	}
	if ( $values ) {
		$food_amounts = (array) ( $values['food_amounts'] ?? array() );
		if ( empty( $values['food_amounts'] ) && ! empty( $values['foods'] ) ) {
			$food_amounts = array_fill_keys( (array) $values['foods'], 1 );
		}
	}
	$form_status = $values['status'] ?? ( $rsvp ? $rsvp->status : 'yes' );
	$form_count  = isset( $values['children_count'] ) ? (int) $values['children_count'] : ( $rsvp && isset( $rsvp->children_count ) ? (int) $rsvp->children_count : 0 );
	$party_choices = at_gathering_party_roster_choices();
	if ( $linked_guest && ! empty( $linked_guest->hidden_from_picker ) ) {
		$party_choices[] = (object) array( 'id' => (int) $linked_guest->id, 'display_name' => (string) $linked_guest->display_name );
	}
	$assigned_ids = array();
	$unavailable_ids = array();
	if ( at_gathering_party_choices_authorized() ) {
		global $wpdb;
		$assignments_table = at_gathering_assignments_table();
		$roster_table = at_gathering_roster_table();
		$rsvps_table = at_gathering_table();
		$unavailable_ids = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT guest_id FROM {$assignments_table} WHERE rsvp_user_id <> %d UNION SELECT guest.id FROM {$roster_table} AS guest INNER JOIN {$rsvps_table} AS rsvp ON rsvp.user_id = guest.user_id WHERE guest.user_id <> %d",
					$user->ID,
					$user->ID
				)
			)
		);
	}
	if ( ! array_key_exists( 'party_guest_ids', $values ) && at_gathering_party_choices_authorized() ) {
		global $wpdb;
		$assigned_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT guest_id FROM ' . at_gathering_assignments_table() . ' WHERE rsvp_user_id = %d', $user->ID ) ) );
	}
	$pending_party_choices = array();
	if ( at_gathering_party_choices_authorized() ) {
		global $wpdb;
		$pending_party_choices = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT g.id, CASE WHEN g.user_id IS NOT NULL THEN account.display_name ELSE g.display_name END AS display_name, g.claim_state FROM " . at_gathering_assignments_table() . ' a INNER JOIN ' . at_gathering_roster_table() . ' g ON g.id = a.guest_id LEFT JOIN ' . $wpdb->users . " account ON account.ID = g.user_id WHERE a.rsvp_user_id = %d AND g.claim_state IN ('requested', 'invited') ORDER BY display_name ASC, g.id ASC",
				$user->ID
			)
		);
	}
	if ( array_key_exists( 'party_guest_ids', $values ) ) {
		$assigned_ids = array_map( 'intval', (array) $values['party_guest_ids'] );
	}
	if ( $linked_guest ) {
		$assigned_ids[] = (int) $linked_guest->id;
	}
	$can_view_contributors = $user->exists();
	$guest_assignment = $linked_guest ? at_gathering_party_assignment_for_guest( (int) $linked_guest->id ) : null;
	$included_party_rsvp = null;
	$included_party_owner = null;
	if ( $guest_assignment && ! (int) $guest_assignment->is_owner && (int) $guest_assignment->rsvp_user_id !== (int) $user->ID && ! $rsvp ) {
		$included_party_rsvp = at_gathering_get_rsvp( (int) $guest_assignment->rsvp_user_id );
		if ( $included_party_rsvp ) {
			$included_party_owner = get_user_by( 'id', (int) $guest_assignment->rsvp_user_id );
		}
	}

	ob_start();
	?>
		<div class="at-rsvp-app" data-party-invite-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-party-invite-nonce="<?php echo at_gathering_signups_open() ? esc_attr( wp_create_nonce( 'at_party_invitation' ) ) : ''; ?>" data-party-leave-nonce="<?php echo esc_attr( wp_create_nonce( 'at_leave_party' ) ); ?>">
			<?php if ( $included_party_owner ) : ?>
				<div class="at-party-included" data-party-leave-panel>
					<?php if ( in_array( $included_party_rsvp->status, array( 'yes', 'maybe' ), true ) ) : ?>
						<p><strong>You’re included in <?php echo esc_html( $included_party_owner->display_name ); ?>’s RSVP.</strong> You don’t need to submit a separate RSVP to be counted.</p>
					<?php else : ?>
						<p><strong><?php echo esc_html( $included_party_owner->display_name ); ?> has you listed in their RSVP, but they can’t make it.</strong> Remove yourself from their party if you’d like to submit your own RSVP.</p>
					<?php endif; ?>
					<button type="button" class="at-party-leave-button" data-party-leave>Remove me from their party</button>
					<p class="at-party-leave-status" role="status" aria-live="polite"></p>
				</div>
			<?php endif; ?>
		<?php if ( isset( $_GET['at_rsvp'] ) && 'error' === sanitize_key( $_GET['at_rsvp'] ) ) : ?>
			<div class="at-success at-error" role="alert"><strong>We could not save that RSVP.</strong><br><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['at_message'] ?? 'Please check the form and try again.' ) ) ); ?></div>
		<?php endif; ?>
		<?php if ( ! $included_party_owner ) : ?>
		<form id="at-rsvp-form" class="at-rsvp-form" data-party-roster-nonce="<?php echo esc_attr( wp_create_nonce( 'at_party_roster_choices' ) ); ?>" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
			<div class="at-rsvp-intro">
				<h2>Will you join us?</h2>
				<p>Let us know if you can make it, who’s joining you, and what you might bring.</p>
			</div>
			<input type="hidden" name="at_return_url" value="<?php echo esc_url( get_permalink() ); ?>">
			<?php wp_nonce_field( 'at_save_rsvp', 'at_rsvp_nonce' ); ?>
			<?php wp_nonce_field( 'at_rsvp_signin', 'at_rsvp_signin_nonce' ); ?>
			<input type="hidden" name="_at_rsvp_touched" value="0">
			<button class="at-default-submit" type="submit" name="action" value="at_save_rsvp" tabindex="-1" aria-hidden="true">Save RSVP</button>
			<fieldset>
				<legend>Attendance</legend>
				<div class="at-choice-row">
					<label><input type="radio" name="at_status" value="yes" <?php checked( $form_status, 'yes' ); ?>> I’m coming</label>
					<label><input type="radio" name="at_status" value="maybe" <?php checked( $form_status, 'maybe' ); ?>> Maybe</label>
					<label><input type="radio" name="at_status" value="no" <?php checked( $form_status, 'no' ); ?>> I can’t make it</label>
				</div>
			</fieldset>
			<?php if ( at_gathering_party_choices_authorized() ) : ?>
				<fieldset class="at-party-roster"><legend>Adults in your party</legend><p class="at-field-help">You’re included automatically. Search or browse to add the adults coming with you.</p>
					<?php foreach ( $party_choices as $choice ) : $is_you = $linked_guest && (int) $linked_guest->id === (int) $choice->id; $is_unavailable = ! $is_you && in_array( (int) $choice->id, $unavailable_ids, true ); ?>
						<label class="<?php echo $is_unavailable ? 'is-unavailable' : ''; ?>" data-party-owner="<?php echo $is_you ? 'true' : 'false'; ?>"><input type="checkbox" name="at_party_guest_ids[]" value="<?php echo esc_attr( $choice->id ); ?>" <?php checked( in_array( (int) $choice->id, $assigned_ids, true ) ); ?> <?php disabled( $is_you || $is_unavailable ); ?>> <span><?php echo esc_html( $choice->display_name ); ?><?php echo $is_you ? ' (you)' : ( $is_unavailable ? ' (already RSVP’d)' : '' ); ?></span></label>
					<?php endforeach; ?>
					<?php foreach ( $pending_party_choices as $choice ) : ?>
						<label class="at-party-pending-choice" data-party-state="<?php echo esc_attr( $choice->claim_state ); ?>"><input type="checkbox" name="at_party_guest_ids[]" value="<?php echo esc_attr( $choice->id ); ?>" <?php checked( in_array( (int) $choice->id, $assigned_ids, true ) ); ?>><span><span data-party-name><?php echo esc_html( $choice->display_name ); ?></span> <small><?php echo 'requested' === $choice->claim_state ? 'Host review pending' : 'Invitation sent · waiting for sign-up'; ?></small></span></label>
					<?php endforeach; ?>
				</fieldset>
			<?php elseif ( is_user_logged_in() && ! at_gathering_party_choices_authorized() ) : ?>
				<p class="at-field-help">To RSVP, first claim your invitation from the <a href="<?php echo esc_url( home_url( '/signup/' ) ); ?>">guest setup page</a>.</p>
			<?php endif; ?>
			<label>Children (ages 0–17)
				<select name="at_children_count"><?php for ( $i = 0; $i <= 12; $i++ ) : ?><option value="<?php echo esc_attr( $i ); ?>" <?php selected( $form_count, $i ); ?>><?php echo esc_html( $i ); ?></option><?php endfor; ?></select>
			</label>
			<label>Dietary notes (optional)
				<textarea name="at_dietary" rows="3" placeholder="Any allergies or dietary needs?"><?php echo esc_textarea( $values['dietary'] ?? ( $rsvp ? $rsvp->dietary : '' ) ); ?></textarea>
			</label>
			<fieldset>
				<legend>What could you bring?</legend>
				<p class="at-field-help"><?php echo $can_view_contributors ? 'Enter how many of each dish you could bring. Current amounts and contributors are shown below.' : 'Enter how many of each dish you could bring. Sign in to see who else is bringing each item.'; ?></p>
				<div class="at-food-list">
					<?php foreach ( $foods as $food ) : ?>
						<?php $food_key = md5( $food ); $amount = min( 9999, absint( $food_amounts[ $food ] ?? 0 ) ); $goal = (int) ( $goals[ $food ] ?? 0 ); ?>
						<div class="at-food-choice">
							<div class="at-food-choice-controls">
								<div class="at-food-heading">
									<strong id="at-food-<?php echo esc_attr( $food_key ); ?>"><?php echo esc_html( $food ); ?></strong>
									<span class="at-food-total">Total: <?php echo esc_html( (int) ( $counts[ $food ] ?? 0 ) ); ?></span>
										<label class="at-food-bringing"><input type="checkbox" name="at_food_offers[<?php echo esc_attr( $food_key ); ?>]" value="1" aria-label="Bringing <?php echo esc_attr( $food ); ?>" <?php checked( $amount > 0 ); ?>><span>Bringing</span></label>
								</div>
								<label class="at-food-amount" for="at-food-amount-<?php echo esc_attr( $food_key ); ?>">How many?</label>
								<input id="at-food-amount-<?php echo esc_attr( $food_key ); ?>" type="number" name="at_food_amounts[<?php echo esc_attr( $food_key ); ?>]" aria-label="<?php echo esc_attr( $food ); ?>" <?php if ( ! empty( $units[ $food ] ) ) : ?>aria-describedby="at-food-unit-<?php echo esc_attr( $food_key ); ?>" <?php endif; ?>min="0" max="9999" step="1" value="<?php echo esc_attr( $amount ); ?>">
								<?php if ( ! empty( $units[ $food ] ) ) : ?><small id="at-food-unit-<?php echo esc_attr( $food_key ); ?>" class="at-food-unit-note"><?php echo esc_html( $units[ $food ] ); ?></small><?php endif; ?>
							</div>
							<div class="at-food-summary">
								<span>Goal: <?php echo $goal ? esc_html( $goal ) : 'not set'; ?></span>
								<?php if ( ! empty( $food_contributors[ $food ] ) ) : ?>
									<div class="at-food-contributors">
										<?php if ( $can_view_contributors ) : ?>
											<span>Bringing:</span>
											<ul class="at-party-flow" role="list" aria-label="Parties bringing <?php echo esc_attr( $food ); ?>">
												<?php foreach ( $food_contributors[ $food ] as $party_index => $contributor ) : ?>
													<?php $amount_parts = at_gathering_food_amount_parts( $contributor['amount'], $units[ $food ] ?? '', $unit_plurals[ $food ] ?? '' ); ?>
													<li><span><?php echo esc_html( $contributor['label'] ); ?></span><span class="at-party-amount">&nbsp;(<span class="at-party-amount-quantity"><?php echo esc_html( $amount_parts['quantity'] ); ?></span><?php if ( $amount_parts['unit'] ) : ?>&nbsp;<span class="at-party-amount-unit"><?php echo esc_html( $amount_parts['unit'] ); ?></span><?php endif; ?>)</span></li>
												<?php endforeach; ?>
											</ul>
										<?php else : ?>
											<span><button class="at-link-button" type="submit" name="action" value="at_rsvp_signin" formnovalidate>Sign in to see who is bringing it</button></span>
										<?php endif; ?>
									</div>
								<?php endif; ?>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
				<?php if ( $custom_food_counts ) : ?>
					<div class="at-custom-food-list" aria-label="Other things people are bringing">
						<p class="at-field-help">Other things people are bringing</p>
						<ul>
							<?php foreach ( $custom_food_counts as $item ) : ?>
								<li>
									<span><?php echo esc_html( $item['label'] ); ?></span><span class="at-custom-food-total">Total: <?php echo esc_html( (int) $item['count'] ); ?></span>
									<div class="at-custom-food-meta">
										<?php if ( $can_view_contributors ) : ?>
											<span>Bringing:</span>
											<ul class="at-party-flow" role="list" aria-label="Parties bringing <?php echo esc_attr( $item['label'] ); ?>">
												<?php foreach ( $item['names'] as $party_index => $contributor ) : ?>
													<?php $amount_parts = at_gathering_food_amount_parts( $contributor['amount'] ); ?>
													<li><span><?php echo esc_html( $contributor['label'] ); ?></span><span class="at-party-amount">&nbsp;(<span class="at-party-amount-quantity"><?php echo esc_html( $amount_parts['quantity'] ); ?></span>)</span></li>
												<?php endforeach; ?>
											</ul>
										<?php else : ?>
											<small><button class="at-link-button" type="submit" name="action" value="at_rsvp_signin" formnovalidate>Sign in to see who</button></small>
										<?php endif; ?>
									</div>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endif; ?>
				<div class="at-custom-food-fields">
					<label>Something else?
						<input type="text" name="at_custom_food" value="<?php echo esc_attr( $values['custom_food'] ?? ( $rsvp ? $rsvp->custom_food : '' ) ); ?>" placeholder="Add a dish or drink">
					</label>
					<label>Amount
						<input type="number" name="at_custom_food_amount" aria-label="Amount of something else" min="0" max="9999" step="1" value="<?php echo esc_attr( min( 9999, absint( $values['custom_food_amount'] ?? ( $food_amounts[ $rsvp->custom_food ?? '' ] ?? 0 ) ) ) ); ?>">
					</label>
				</div>
			</fieldset>
			<label>Anything else for the hosts? (optional)
				<textarea name="at_notes" rows="3" placeholder="Add a note for the hosts"><?php echo esc_textarea( $values['notes'] ?? ( $rsvp ? $rsvp->notes : '' ) ); ?></textarea>
			</label>
			<?php if ( ! $user->exists() ) : ?><p class="at-form-login-note at-form-login-note-top">Already claimed your invitation? <button class="at-link-button" type="submit" name="action" value="at_rsvp_signin" formnovalidate>Sign in first</button>. Your RSVP draft will be kept.</p><?php endif; ?>
			<p class="at-form-actions at-rsvp-submit-actions"><button class="at-button" type="submit" name="action" value="at_save_rsvp"><?php echo $rsvp ? 'Update my RSVP' : 'Save my RSVP'; ?></button></p>
		</form>
		<?php endif; ?>
	</div>
	<?php
	return ob_get_clean();
}
function at_gathering_rsvp_confirmation_shortcode() {
	$user = wp_get_current_user();
	$saved = isset( $_GET['at_rsvp'] ) && 'saved' === sanitize_key( $_GET['at_rsvp'] );
	$mail_failed = 'failed' === ( $_GET['at_mail'] ?? '' );
	$rsvp = $user->exists() ? at_gathering_get_rsvp( $user->ID ) : null;
	$party_names = array();
	if ( $saved && $rsvp ) {
		$party_names = at_gathering_party_display_names( $user->ID );
	}

	ob_start();
	?>
	<div class="at-confirmation-app">
		<?php if ( $saved ) : ?>
			<div class="at-success at-confirmation-box" role="status">
				<strong>Thanks — you’re on the list.</strong>
				<?php if ( $mail_failed ) : ?>
					<p>Your RSVP was saved, but the confirmation email could not be sent. Please tell the hosts.</p>
				<?php else : ?>
					<p>We sent a copy of your RSVP to <?php echo esc_html( $user->user_email ); ?>.</p>
				<?php endif; ?>
				<?php if ( $rsvp ) : ?><p><strong>Attendance:</strong> <?php echo esc_html( at_gathering_status_label( $rsvp->status ) ); ?></p><p><strong>Adults reserved:</strong> <?php echo esc_html( implode( ', ', $party_names ) ?: 'Your RSVP owner' ); ?></p><p><strong>Children:</strong> <?php echo esc_html( (int) ( $rsvp->children_count ?? 0 ) ); ?></p><?php endif; ?>
			</div>
			<div class="at-confirmation-next-steps">
				<p>You can update your RSVP any time, or visit the gathering spaces to say hello and share photos.</p>
				<p class="at-actions">
					<a class="at-button" href="<?php echo esc_url( home_url( '/rsvp/' ) ); ?>">Review my RSVP</a>
					<a class="at-button is-secondary" href="<?php echo esc_url( home_url( '/forum/' ) ); ?>">Visit the forum</a>
				</p>
			</div>
		<?php else : ?>
			<div class="at-access-note">
				<p>This page confirms an RSVP after it has been saved.</p>
				<p><a href="<?php echo esc_url( home_url( '/rsvp/' ) ); ?>">Go to the RSVP form</a>.</p>
			</div>
		<?php endif; ?>
	</div>
	<?php
	return ob_get_clean();
}

function at_gathering_confirmation_message( $user, $status, $guest_count, $party_names, $foods, $dietary, $notes, $greeting_name = '', $food_amounts = array() ) {
	$details = at_gathering_event_details();
	$event_lines = array_filter(
		array(
			implode( ' · ', array_filter( array( $details['date'], $details['time'] ) ) ),
			$details['address'],
		),
		'strlen'
	);
	$food_text = $foods ? at_gathering_food_amounts_text( $foods, (array) $food_amounts ) : 'Nothing chosen yet';
	$greeting_name = $greeting_name ?: ( $user->display_name ?: $user->user_login );
	$group_signup = '';

	return sprintf(
		"Hi %s,\n\nThanks for letting us know about Thanksgiving.\n\nAttendance: %s\nPeople: %d\nNames: %s\nFood: %s\nDietary notes: %s\nNote for the hosts: %s\n\n%s\n\nYou can update your RSVP any time from the site. Your account also gives you access to the forum and shared photos.%s\n\nSee you there!",
		$greeting_name,
		at_gathering_status_label( $status ),
		$guest_count,
		$party_names ?: '—',
		$food_text,
		$dietary ?: 'None noted',
		$notes ?: 'None noted',
		implode( "\n", $event_lines ),
		$group_signup
	);
}

function at_gathering_save_rsvp() {
	global $wpdb;
	if ( ! isset( $_POST['at_rsvp_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['at_rsvp_nonce'] ) ), 'at_save_rsvp' ) ) {
		wp_die( 'Sorry, we could not save that RSVP.' );
	}
	$return = esc_url_raw( wp_unslash( $_POST['at_return_url'] ?? home_url( '/rsvp/' ) ) );
	$status = sanitize_key( wp_unslash( $_POST['at_status'] ?? 'yes' ) );
	$status = in_array( $status, array( 'yes', 'maybe', 'no' ), true ) ? $status : 'yes';
	$children_count = 'no' === $status ? 0 : max( 0, min( 12, absint( $_POST['at_children_count'] ?? 0 ) ) );
	$submitted_amounts = (array) wp_unslash( $_POST['at_food_amounts'] ?? array() );
	$submitted_offers  = (array) wp_unslash( $_POST['at_food_offers'] ?? array() );
	$food_amounts      = array();
	$foods              = array();
	foreach ( at_gathering_foods() as $food ) {
		$amount = min( 9999, absint( $submitted_amounts[ md5( $food ) ] ?? 0 ) );
		if ( ! empty( $submitted_offers[ md5( $food ) ] ) ) {
			$amount = max( 1, $amount );
		}
		if ( $amount > 0 ) {
			$foods[] = $food;
			$food_amounts[ $food ] = $amount;
		}
	}
	$custom_food = sanitize_text_field( wp_unslash( $_POST['at_custom_food'] ?? '' ) );
	$custom_food_amount = min( 9999, absint( $_POST['at_custom_food_amount'] ?? 0 ) );
	$dietary     = sanitize_textarea_field( wp_unslash( $_POST['at_dietary'] ?? '' ) );
	$notes       = sanitize_textarea_field( wp_unslash( $_POST['at_notes'] ?? '' ) );
	if ( $custom_food && $custom_food_amount > 0 && 'no' !== $status ) {
		$foods[] = $custom_food;
		$food_amounts[ $custom_food ] = $custom_food_amount;
	}
	$party_guest_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['at_party_guest_ids'] ?? array() ) ) ) ) );
	// Preserve already-assigned hidden accounts when a member edits their RSVP.
	if ( is_user_logged_in() ) {
		$hidden_assignments = $wpdb->get_col( $wpdb->prepare( 'SELECT a.guest_id FROM ' . at_gathering_assignments_table() . ' a INNER JOIN ' . at_gathering_roster_table() . ' g ON g.id = a.guest_id WHERE a.rsvp_user_id = %d AND g.hidden_from_picker = 1', get_current_user_id() ) );
		$party_guest_ids = array_values( array_unique( array_merge( $party_guest_ids, array_map( 'absint', $hidden_assignments ) ) ) );
	}
	$form_values = compact( 'status', 'children_count', 'party_guest_ids', 'dietary', 'foods', 'food_amounts', 'custom_food', 'custom_food_amount', 'notes' );
	$user = wp_get_current_user();
	$owner_guest = $user->exists() ? at_gathering_roster_guest_by_user( $user->ID ) : null;
	if ( ! $user->exists() || ! $owner_guest || 'claimed' !== $owner_guest->claim_state ) {
		at_gathering_require_open_signups();
		$token = strtolower( wp_generate_password( 32, false, false ) );
		set_transient( 'at_gathering_rsvp_draft_' . $token, $form_values, 30 * MINUTE_IN_SECONDS );
		$return_with_draft = add_query_arg( 'at_rsvp_draft', $token, $return );
		$claim_url = apply_filters( 'at_gathering_rsvp_claim_setup_url', add_query_arg( 'at_rsvp_draft', $token, home_url( '/signup/' ) ), $return_with_draft, $token );
		$pending_guest = $user->exists() ? at_gathering_roster_guest_by_email( $user->user_email ) : null;
		if ( $user->exists() && $pending_guest && 'invited' === $pending_guest->claim_state && function_exists( 'at_gathering_send_claim_link' ) ) {
			$rate_limited = function_exists( 'at_gathering_invitation_rate_limited' ) && at_gathering_invitation_rate_limited( $user->user_email );
			if ( ! $rate_limited ) {
				at_gathering_send_claim_link( $user->user_email, $token );
			}
			$claim_url = add_query_arg(
				array(
					'at_setup_result' => 'requested',
					'at_rsvp_draft'   => $token,
				),
				home_url( '/signup/' )
			);
		}
		wp_safe_redirect( $claim_url );
		exit;
	}
	if ( ! at_gathering_party_choices_authorized() ) {
		at_gathering_redirect_error( $return, 'Claim your invitation before saving a party RSVP.', $form_values );
	}
	$owner_assignment = at_gathering_party_assignment_for_guest( (int) $owner_guest->id );
	if ( $owner_assignment && ! (int) $owner_assignment->is_owner && (int) $owner_assignment->rsvp_user_id !== (int) $user->ID && ! at_gathering_get_rsvp( (int) $owner_assignment->rsvp_user_id ) ) {
		$released = at_gathering_transaction(
			static function () use ( $wpdb, $owner_guest, $owner_assignment ) {
				$table = at_gathering_assignments_table();
				$locked = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE guest_id = %d LIMIT 1 FOR UPDATE", (int) $owner_guest->id ) );
				if ( ! $locked ) {
					return true;
				}
				if ( (int) $locked->rsvp_user_id !== (int) $owner_assignment->rsvp_user_id || (int) $locked->is_owner ) {
					return new WP_Error( 'at_stale_party_reservation', 'This account is already reserved to another party. Please ask the hosts to review your RSVP.' );
				}
				$saved_rsvp = $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM ' . at_gathering_table() . ' WHERE user_id = %d LIMIT 1 FOR UPDATE', (int) $locked->rsvp_user_id ) );
				if ( $saved_rsvp ) {
					return new WP_Error( 'at_stale_party_reservation', 'This account is already reserved to a saved RSVP. Please use the included guest prompt on that RSVP page.' );
				}
				return 1 === $wpdb->delete( $table, array( 'guest_id' => (int) $owner_guest->id, 'rsvp_user_id' => (int) $owner_assignment->rsvp_user_id, 'is_owner' => 0 ), array( '%d', '%d', '%d' ) )
					? true
					: new WP_Error( 'at_stale_party_reservation', 'The earlier party reservation could not be released. Please ask the hosts to review your RSVP.' );
			}
		);
		if ( is_wp_error( $released ) ) {
			at_gathering_redirect_error( $return, $released->get_error_message(), $form_values );
		}
	}
	$party_guest_ids[] = (int) $owner_guest->id;
	$party_guest_ids = array_values( array_unique( array_filter( array_map( 'absint', $party_guest_ids ) ) ) );
	foreach ( $party_guest_ids as $guest_id ) {
		$choice = at_gathering_roster_guest( $guest_id );
		$assignment = $choice ? at_gathering_party_assignment_for_guest( $guest_id ) : null;
		$pending_for_this_party = $assignment && (int) $assignment->rsvp_user_id === (int) $user->ID && empty( $choice->user_id ) && in_array( $choice->claim_state, array( 'requested', 'invited' ), true );
		if ( ! $choice || ( 'claimed' !== $choice->claim_state && ! $pending_for_this_party ) ) {
			at_gathering_redirect_error( $return, 'One selected adult is no longer available. Please review the party choices.', $form_values );
		}
	}

	$data = array(
		'user_id'     => $user->ID,
		'status'      => $status,
		// Keep the legacy fields for host reconciliation; never infer guests from them.
		'guest_count' => (int) ( ( at_gathering_get_rsvp( $user->ID )->guest_count ?? 1 ) ),
		'guest_names' => (string) ( ( at_gathering_get_rsvp( $user->ID )->guest_names ?? '' ) ),
		'children_count' => $children_count,
		'dietary'     => $dietary,
		'foods'       => wp_json_encode( $foods ),
		'food_amounts' => wp_json_encode( $food_amounts ),
		'custom_food' => $custom_food,
		'notes'       => $notes,
		'updated_at'  => current_time( 'mysql' ),
	);

	global $wpdb;
	$existing = at_gathering_get_rsvp( $user->ID );
	$data['created_at'] = $existing ? $existing->created_at : current_time( 'mysql' );
	$write_rsvp = static function () use ( $wpdb, $data, $user ) {
		$updated = $wpdb->replace( at_gathering_table(), $data, array( '%d', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ) );
		return false === $updated ? new WP_Error( 'at_party_write_failed', 'The RSVP details could not be saved.' ) : true;
	};
	$saved = at_gathering_replace_party_assignments( $user->ID, $party_guest_ids, $write_rsvp );
	if ( is_wp_error( $saved ) ) {
		$message = 'at_party_assignment_conflict' === $saved->get_error_code() ? $saved->get_error_message() . ' Please contact the hosts.' : $saved->get_error_message();
		at_gathering_redirect_error( $return, $message, $form_values );
	}
	if ( function_exists( 'wp_cache_clear_cache' ) ) {
		wp_cache_clear_cache();
	}

	$party_names = array();
	foreach ( $party_guest_ids as $guest_id ) { $guest = at_gathering_roster_guest( $guest_id ); if ( $guest ) { $party_names[] = $guest->display_name; } }
	$total_people = 'no' === $status ? 0 : count( $party_guest_ids ) + $children_count;
	$message = at_gathering_confirmation_message( $user, $status, $total_people, implode( ', ', $party_names ) . ( $children_count ? ' · ' . $children_count . ' children' : '' ), $foods, $data['dietary'], $data['notes'], '', $food_amounts );
	$mail_ok = wp_mail( $user->user_email, 'Your Armstrong Thanksgiving RSVP', $message );
	wp_safe_redirect( add_query_arg( array( 'at_rsvp' => 'saved', 'at_mail' => $mail_ok ? 'sent' : 'failed' ), home_url( '/rsvp-confirmation/' ) ) );
	exit;
}
// Let the local acceptance suite inspect the final message after all theme
// filters have run, without handing test mail to a real transport.
if ( 'local' === wp_get_environment_type() ) {
	add_filter(
		'pre_wp_mail',
		static function ( $return, $args ) {
			set_transient( 'at_gathering_last_test_mail', $args, MINUTE_IN_SECONDS );
			return true;
		},
		100,
		2
	);
	add_action(
		'wp_ajax_at_gathering_last_test_mail',
		static function () {
			wp_send_json_success( get_transient( 'at_gathering_last_test_mail' ) );
		}
	);
}

/** New roster based party writes remain closed until a host reviews legacy names. */
function at_gathering_party_legacy_names_fingerprint( $rows = null ) {
	global $wpdb;
	if ( 0 === func_num_args() ) {
		$rows = $wpdb->get_results( 'SELECT user_id, guest_count, guest_names FROM ' . at_gathering_table() . " WHERE guest_names <> '' OR guest_count > 1 ORDER BY user_id ASC" );
	}
	$fingerprint_rows = array();
	foreach ( (array) $rows as $row ) {
		$fingerprint_rows[] = array(
			'user_id'     => absint( is_array( $row ) ? ( $row['user_id'] ?? 0 ) : ( $row->user_id ?? 0 ) ),
			'guest_count' => absint( is_array( $row ) ? ( $row['guest_count'] ?? 1 ) : ( $row->guest_count ?? 1 ) ),
			'guest_names' => (string) ( is_array( $row ) ? ( $row['guest_names'] ?? '' ) : ( $row->guest_names ?? '' ) ),
		);
	}
	usort(
		$fingerprint_rows,
		static function ( $a, $b ) {
			return $a['user_id'] <=> $b['user_id'];
		}
	);
	return hash( 'sha256', wp_json_encode( $fingerprint_rows ) );
}

function at_gathering_party_rsvps_enabled() {
	if ( ! get_option( 'at_gathering_party_reconciliation_complete', false ) ) {
		return false;
	}
	$reviewed_hash = (string) get_option( 'at_gathering_party_reconciliation_review_hash', '' );
	return $reviewed_hash && hash_equals( $reviewed_hash, at_gathering_party_legacy_names_fingerprint() );
}

function at_gathering_reconcile_legacy_parties() {
	if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['at_party_reconcile_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['at_party_reconcile_nonce'] ) ), 'at_party_reconcile' ) ) {
		wp_die( 'Sorry, only a host can confirm legacy party review.' );
	}
	$reviewed_hash = sanitize_text_field( wp_unslash( $_POST['at_party_reconcile_hash'] ?? '' ) );
	if ( ! $reviewed_hash || ! hash_equals( $reviewed_hash, at_gathering_party_legacy_names_fingerprint() ) ) {
		wp_safe_redirect( admin_url( 'admin.php?page=at-gathering&at_party_reconcile=changed' ) );
		exit;
	}
	update_option( 'at_gathering_party_reconciliation_complete', true );
	update_option( 'at_gathering_party_reconciliation_reviewed_at', current_time( 'mysql' ) );
	update_option( 'at_gathering_party_reconciliation_review_hash', $reviewed_hash );
	wp_safe_redirect( admin_url( 'admin.php?page=at-gathering&at_party_reconcile=complete' ) );
	exit;
}
function at_gathering_admin_menu() {
	add_menu_page( 'Gathering RSVPs', 'Gathering RSVPs', 'manage_options', 'at-gathering', 'at_gathering_admin_page', 'dashicons-heart', 26 );
}
function at_gathering_save_topic_subscribe_visibility() {
	$visibility = sanitize_key( wp_unslash( $_POST['at_topic_subscribe_visibility'] ?? '' ) );
	if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['at_topic_subscribe_nonce'] ?? '' ) ), 'at_save_topic_subscribe_visibility' ) || ! in_array( $visibility, array( 'everyone', 'admin', 'off' ), true ) ) {
		wp_die( 'Sorry, the topic subscription setting could not be saved.' );
	}
	update_option( 'at_gathering_topic_subscribe_visibility', $visibility );
	wp_safe_redirect( admin_url( 'admin.php?page=at-gathering&at_topic_subscribe=saved' ) );
	exit;
}

function at_gathering_admin_page() {
	global $wpdb;
	$rows   = $wpdb->get_results( 'SELECT * FROM ' . at_gathering_table() . ' ORDER BY updated_at DESC' );
	$foods  = at_gathering_foods();
	$counts = at_gathering_food_counts();
	$goals  = at_gathering_food_goals();
	$units  = at_gathering_food_units();
	$unit_plurals = at_gathering_food_unit_plurals();
	$admins = get_users( array( 'role' => 'administrator', 'orderby' => 'display_name', 'order' => 'ASC' ) );
	$event  = at_gathering_event_details();
	?>
	<div class="wrap at-gathering-admin">
		<h1>Gathering RSVPs</h1>
		<?php if ( 'saved' === ( $_GET['at_topic_subscribe'] ?? '' ) ) : ?><div class="notice notice-success is-dismissible"><p>Topic subscription setting saved.</p></div><?php endif; ?>
		<p>Host view: attendance, notes, and what is coming to the table.</p>
		<?php if ( 'removed' === ( $_GET['at_rsvp'] ?? '' ) ) : ?><div class="notice notice-success is-dismissible"><p>RSVP removed.</p></div><?php elseif ( 'not_found' === ( $_GET['at_rsvp'] ?? '' ) ) : ?><div class="notice notice-warning is-dismissible"><p>That RSVP was already removed.</p></div><?php endif; ?>
		<?php
		$attendance = array( 'yes' => 0, 'maybe' => 0, 'no' => 0 );
		$expected_people = 0;
		$party_assignments_authoritative = at_gathering_party_rsvps_enabled();
		foreach ( $rows as $attendance_row ) {
			$attendance[ $attendance_row->status ] = ( $attendance[ $attendance_row->status ] ?? 0 ) + 1;
			if ( 'yes' === $attendance_row->status ) {
				$assigned_adults = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . at_gathering_assignments_table() . ' WHERE rsvp_user_id = %d', $attendance_row->user_id ) );
				// Partial host mappings do not replace legacy totals until reconciliation is confirmed.
				$adults = $party_assignments_authoritative && $assigned_adults ? $assigned_adults : (int) $attendance_row->guest_count;
				$expected_people += $adults + (int) ( $attendance_row->children_count ?? 0 );
			}
		}
		?>
		<p class="at-party-totals"><strong><?php echo esc_html( $expected_people ); ?></strong> expected attendees · <strong><?php echo esc_html( $attendance['maybe'] ); ?></strong> maybe parties · <strong><?php echo esc_html( $attendance['no'] ); ?></strong> no parties</p>
		<?php if ( 'updated' === ( $_GET['at_party'] ?? '' ) ) : ?><div class="notice notice-success is-dismissible"><p>Party assignments updated.</p></div><?php elseif ( 'error' === ( $_GET['at_party'] ?? '' ) ) : ?><div class="notice notice-error is-dismissible"><p>The party assignments could not be updated because of a conflict. Review the current assignments and try again.</p></div><?php endif; ?>
		<?php if ( 'saved' === ( $_GET['at_signups'] ?? '' ) ) : ?>
			<div class="notice notice-success is-dismissible"><p>Signup setting saved.</p></div>
		<?php endif; ?>
		<?php $open = at_gathering_signups_open(); ?>
		<form id="at-signups" class="at-signups" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="at_save_signups">
			<input type="hidden" name="at_signups" value="<?php echo $open ? 'closed' : 'open'; ?>">
			<?php wp_nonce_field( 'at_save_signups' ); ?>
			<div>
				<h2>Signups are <?php echo $open ? 'open' : 'closed'; ?></h2>
				<p><?php echo $open ? 'Closing signups pauses new accounts, invitation requests and setup links.' : 'New accounts, invitation requests and setup links are paused.'; ?> Existing members can still submit and edit RSVPs.</p>
			</div>
			<button class="button <?php echo $open ? 'button-secondary' : 'button-primary'; ?>" type="submit"><?php echo $open ? 'Close signups' : 'Reopen signups'; ?></button>
		</form>
		<h2>Legacy party reconciliation</h2>
		<?php if ( 'changed' === ( $_GET['at_party_reconcile'] ?? '' ) ) : ?><div class="notice notice-error inline"><p>The legacy party list changed while you were reviewing it. Please review the current names and confirm again.</p></div><?php endif; ?>
		<?php if ( 'error' === ( $_GET['at_legacy_owner'] ?? '' ) ) : ?><div class="notice notice-error inline"><p>The legacy owner could not be linked. Confirm the account email and roster selection, then resolve any existing link or assignment conflict.</p></div><?php elseif ( 'saved' === ( $_GET['at_legacy_owner'] ?? '' ) ) : ?><div class="notice notice-success inline"><p>Legacy RSVP owner linked. Review and assign the legacy party adults below before confirming reconciliation.</p></div><?php endif; ?>
		<?php if ( at_gathering_party_rsvps_enabled() ) : ?>
			<div class="notice notice-success inline"><p>Legacy party names have been reviewed. Roster based party saves are enabled.</p></div>
		<?php else : ?>
			<div class="notice notice-warning inline"><p>Guest party saves are locked until a host links legacy owners and assigns known adults explicitly. Names are preserved as entered and are never matched automatically. Use each RSVP’s party editor below, then confirm this snapshot.</p></div>
			<div class="at-gathering-responsive-table" role="region" aria-label="Legacy party reconciliation" tabindex="0" style="max-width:100%; overflow-x:auto;">
			<table class="widefat striped at-legacy-party-list"><thead><tr><th>RSVP owner</th><th>Legacy party names</th><th>Owner roster link</th><th>Updated</th></tr></thead><tbody>
			<?php
			$legacy_rows = $wpdb->get_results( 'SELECT r.user_id, r.guest_count, r.guest_names, r.updated_at, u.display_name, u.user_email FROM ' . at_gathering_table() . ' r LEFT JOIN ' . $wpdb->users . ' u ON u.ID = r.user_id WHERE r.guest_names <> \'\' OR r.guest_count > 1 ORDER BY r.updated_at DESC' );
			$legacy_hash = at_gathering_party_legacy_names_fingerprint( $legacy_rows );
			if ( ! $legacy_rows ) :
				?><tr><td colspan="4">No legacy party names are waiting for review.</td></tr><?php
			else :
				foreach ( $legacy_rows as $legacy_row ) :
					$legacy_owner = at_gathering_roster_guest_by_user( $legacy_row->user_id );
					?><tr><td data-label="RSVP owner"><?php echo esc_html( $legacy_row->display_name ?: 'Unknown account #' . absint( $legacy_row->user_id ) ); ?> (user ID <?php echo esc_html( $legacy_row->user_id ); ?>)</td><td data-label="Legacy party names"><?php echo esc_html( $legacy_row->guest_names ?: 'Names not recorded' ); ?><br><small>Legacy guest count: <?php echo esc_html( $legacy_row->guest_count ); ?></small></td><td data-label="Owner roster link"><?php if ( $legacy_owner ) : ?><strong><?php echo esc_html( $legacy_owner->display_name ); ?></strong> (linked)<?php else : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="at_legacy_owner_link"><input type="hidden" name="at_legacy_user_id" value="<?php echo esc_attr( $legacy_row->user_id ); ?>"><?php wp_nonce_field( 'at_legacy_owner_' . absint( $legacy_row->user_id ), 'at_legacy_owner_nonce' ); ?><label><span class="screen-reader-text">Roster guest for <?php echo esc_html( $legacy_row->display_name ); ?></span><select name="at_legacy_guest_id" required><option value="">Select roster guest</option><?php foreach ( $wpdb->get_results( "SELECT guest.id, CASE WHEN guest.user_id IS NOT NULL THEN account.display_name ELSE guest.display_name END AS display_name, guest.email_normalized FROM " . at_gathering_roster_table() . ' AS guest LEFT JOIN ' . $wpdb->users . " AS account ON account.ID = guest.user_id ORDER BY CASE WHEN guest.user_id IS NOT NULL THEN account.display_name ELSE guest.display_name END ASC, guest.id ASC" ) as $roster_guest ) : ?><option value="<?php echo esc_attr( $roster_guest->id ); ?>"><?php echo esc_html( $roster_guest->display_name . ' · ' . $roster_guest->email_normalized ); ?></option><?php endforeach; ?></select></label><label><span class="screen-reader-text">Confirm current email for <?php echo esc_html( $legacy_row->display_name ); ?></span><input type="email" name="at_legacy_confirmed_email" value="<?php echo esc_attr( $legacy_row->user_email ); ?>" required></label><button class="button" type="submit">Link owner</button></form><?php endif; ?></td><td data-label="Updated"><?php echo esc_html( mysql2date( 'j M Y, H:i', $legacy_row->updated_at ) ); ?></td></tr><?php
				endforeach;
			endif;
			?>
			</tbody></table>
			</div>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="at_party_reconcile">
				<input type="hidden" name="at_party_reconcile_hash" value="<?php echo esc_attr( $legacy_hash ); ?>">
				<?php wp_nonce_field( 'at_party_reconcile', 'at_party_reconcile_nonce' ); ?>
				<p><label><input type="checkbox" required> I reviewed the legacy names, linked the owners, and explicitly assigned every known adult who should remain reserved.</label></p>
				<?php submit_button( 'Confirm legacy party review' ); ?>
			</form>
		<?php endif; ?>
		<h2>Event details</h2>
		<p>These details appear on the homepage for signed-in members and in RSVP confirmation emails.</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="at-event-details-form">
			<input type="hidden" name="action" value="at_save_event_details">
			<?php wp_nonce_field( 'at_save_event_details', 'at_event_details_nonce' ); ?>
			<table class="form-table" role="presentation"><tbody>
				<tr><th scope="row"><label for="at-event-date">Date</label></th><td><input class="regular-text" id="at-event-date" name="at_event_date" type="text" value="<?php echo esc_attr( $event['date'] ); ?>" placeholder="Enter the event date"></td></tr>
				<tr><th scope="row"><label for="at-event-time">Time</label></th><td><input class="regular-text" id="at-event-time" name="at_event_time" type="text" value="<?php echo esc_attr( $event['time'] ); ?>" placeholder="e.g. 4:00 pm"></td></tr>
				<tr><th scope="row"><label for="at-event-address">Address</label></th><td><input class="large-text" id="at-event-address" name="at_event_address" type="text" value="<?php echo esc_attr( $event['address'] ); ?>"></td></tr>
			</tbody></table>
			<?php submit_button( 'Save event details' ); ?>
		</form>
		<?php if ( 'saved' === ( $_GET['at_event_details'] ?? '' ) ) : ?><div class="notice notice-success is-dismissible"><p>Event details saved.</p></div><?php endif; ?>
		<h2>Forum topic subscriptions</h2>
		<p>Choose who can see the subscribe button on forum topics.</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="at_save_topic_subscribe_visibility">
			<?php wp_nonce_field( 'at_save_topic_subscribe_visibility', 'at_topic_subscribe_nonce' ); ?>
			<table class="form-table" role="presentation"><tbody><tr><th scope="row"><label for="at-topic-subscribe-visibility">Show subscribe button to</label></th><td><select id="at-topic-subscribe-visibility" name="at_topic_subscribe_visibility"><option value="everyone" <?php selected( at_gathering_topic_subscribe_visibility(), 'everyone' ); ?>>Everyone</option><option value="admin" <?php selected( at_gathering_topic_subscribe_visibility(), 'admin' ); ?>>Admin only</option><option value="off" <?php selected( at_gathering_topic_subscribe_visibility(), 'off' ); ?>>Off</option></select><p class="description">Admin only is the default.</p></td></tr></tbody></table>
			<?php submit_button( 'Save forum settings' ); ?>
		</form>
		<?php if ( 'sent' === ( $_GET['at_sample_mail'] ?? '' ) ) : ?><div class="notice notice-success is-dismissible"><p>Sample RSVP confirmation sent through WordPress mail.</p></div><?php elseif ( 'failed' === ( $_GET['at_sample_mail'] ?? '' ) ) : ?><div class="notice notice-error is-dismissible"><p>WordPress could not send the sample RSVP confirmation.</p></div><?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="at-food-goals">
			<input type="hidden" name="action" value="at_save_food_goals">
			<table class="widefat striped at-admin-foods">
				<thead><tr><th scope="col">Food</th><th scope="col">Unit or size (singular)</th><th scope="col">Plural form</th><th scope="col">Amount offered</th><th scope="col">Amount goal</th></tr></thead>
				<tbody>
					<?php foreach ( $foods as $food ) : $food_key = md5( $food ); ?><tr><td data-label="Food"><?php echo esc_html( $food ); ?></td><td data-label="Unit or size (singular)"><label class="screen-reader-text" for="at-food-unit-<?php echo esc_attr( $food_key ); ?>">Unit or size in singular form for <?php echo esc_html( $food ); ?>, shown on RSVP form</label><input id="at-food-unit-<?php echo esc_attr( $food_key ); ?>" type="text" maxlength="80" name="at_food_units[<?php echo esc_attr( $food_key ); ?>]" value="<?php echo esc_attr( $units[ $food ] ?? '' ); ?>" placeholder="e.g. large tray"></td><td data-label="Plural form"><label class="screen-reader-text" for="at-food-unit-plural-<?php echo esc_attr( $food_key ); ?>">Plural form for <?php echo esc_html( $food ); ?>, shown when amount exceeds one</label><input id="at-food-unit-plural-<?php echo esc_attr( $food_key ); ?>" type="text" maxlength="80" name="at_food_unit_plurals[<?php echo esc_attr( $food_key ); ?>]" value="<?php echo esc_attr( $unit_plurals[ $food ] ?? '' ); ?>" placeholder="optional"><span class="description at-food-plural-preview" aria-live="polite" data-unit-input="at-food-unit-<?php echo esc_attr( $food_key ); ?>">Automatic plural preview: <span></span></span></td><td data-label="Amount offered"><?php echo esc_html( (int) ( $counts[ $food ] ?? 0 ) ); ?></td><td data-label="Amount goal"><label class="screen-reader-text" for="at-food-goal-<?php echo esc_attr( $food_key ); ?>">Goal for <?php echo esc_html( $food ); ?></label><input id="at-food-goal-<?php echo esc_attr( $food_key ); ?>" type="number" min="0" max="9999" step="1" name="at_food_goals[<?php echo esc_attr( $food_key ); ?>]" value="<?php echo esc_attr( $goals[ $food ] ); ?>"></td></tr><?php endforeach; ?>
				</tbody>
			</table>
			<p><button class="button button-primary" type="submit">Save food settings</button> <span class="description">Set an optional unit or size. The RSVP amount uses a simple English plural by default; enter a plural form for irregular words. Leave both unit fields blank for a labeled amount.</span></p>
			<?php wp_nonce_field( 'at_save_food_goals', 'at_food_goals_nonce' ); ?>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="at-add-food">
			<input type="hidden" name="action" value="at_add_food"><input type="text" name="at_food" placeholder="Add another food"><button class="button button-primary">Add food</button><?php wp_nonce_field( 'at_add_food', 'at_food_nonce' ); ?>
		</form>
		<div class="at-gathering-responsive-table" role="region" aria-label="RSVP list" tabindex="0" style="max-width:100%; overflow-x:auto;">
		<table class="widefat striped at-rsvp-admin-list"><thead><tr><th>Friend</th><th>Status</th><th>People</th><th>Food</th><th>Dietary</th><th>Note for hosts</th><th>Updated</th><th>Actions</th></tr></thead><tbody>
		<?php if ( ! $rows ) : ?><tr><td colspan="8">No RSVPs yet.</td></tr><?php endif; ?>
		<?php foreach ( $rows as $row ) : $user = get_user_by( 'id', $row->user_id ); $row_foods = (array) json_decode( $row->foods, true ); $row_food_amounts = at_gathering_rsvp_food_amounts( $row ); $assigned = $wpdb->get_col( $wpdb->prepare( 'SELECT guest_id FROM ' . at_gathering_assignments_table() . ' WHERE rsvp_user_id = %d', $row->user_id ) ); ?>
			<tr><td data-label="Friend"><strong><?php echo esc_html( $user ? $user->display_name : 'Unknown friend' ); ?></strong><br><small><?php echo esc_html( $user ? $user->user_email : '' ); ?></small></td><td data-label="Status"><?php echo esc_html( at_gathering_status_label( $row->status ) ); ?></td><td data-label="People"><?php echo esc_html( count( $assigned ) ); ?> adults + <?php echo esc_html( (int) ( $row->children_count ?? 0 ) ); ?> children<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="at_party_update"><input type="hidden" name="at_rsvp_user_id" value="<?php echo esc_attr( $row->user_id ); ?>"><?php wp_nonce_field( 'at_party_update_' . absint( $row->user_id ), 'at_party_update_nonce' ); ?><select name="at_party_guest_ids[]" multiple aria-label="Adults assigned to this RSVP" style="min-width:16rem;max-width:100%;"><?php foreach ( at_gathering_roster_choices( true ) as $choice ) : if ( (int) $choice->id === (int) ( at_gathering_roster_guest_by_user( $row->user_id )->id ?? 0 ) ) { continue; } ?><option value="<?php echo esc_attr( $choice->id ); ?>" <?php selected( in_array( (int) $choice->id, array_map( 'intval', $assigned ), true ) ); ?>><?php echo esc_html( $choice->display_name ); ?></option><?php endforeach; ?></select><button class="button" type="submit">Save party</button></form></td><td data-label="Food"><?php echo esc_html( at_gathering_food_amounts_text( $row_foods, $row_food_amounts ) ?: '—' ); ?></td><td data-label="Dietary"><?php echo esc_html( $row->dietary ?: '—' ); ?></td><td data-label="Note for hosts"><?php echo esc_html( $row->notes ?: '—' ); ?></td><td data-label="Updated"><?php echo esc_html( mysql2date( 'j M, H:i', $row->updated_at ) ); ?></td><td data-label="Actions"><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="at-remove-rsvp-form"><input type="hidden" name="action" value="at_remove_rsvp"><input type="hidden" name="at_rsvp_user_id" value="<?php echo esc_attr( $row->user_id ); ?>"><?php wp_nonce_field( 'at_remove_rsvp_' . absint( $row->user_id ), 'at_remove_rsvp_nonce' ); ?><button class="button button-secondary" type="submit" onclick="return confirm('Remove this RSVP? The member account will remain.');">Remove RSVP</button></form></td></tr>
		<?php endforeach; ?></tbody></table>
		</div>
		<?php if ( $admins ) : ?>
			<hr>
			<h2>Send a sample confirmation</h2>
			<p>This sends the normal RSVP confirmation through WordPress mail without saving an RSVP.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="at-sample-rsvp-form">
				<input type="hidden" name="action" value="at_send_sample_rsvp_email">
				<div class="at-sample-recipient">
					<label for="at-sample-user">Recipient</label>
					<select id="at-sample-user" name="at_sample_user_id">
						<?php foreach ( $admins as $admin ) : ?><option value="<?php echo esc_attr( $admin->ID ); ?>" <?php selected( $admin->ID, 1 ); ?>><?php echo esc_html( $admin->display_name . ' · ' . $admin->user_email ); ?></option><?php endforeach; ?>
					</select>
				</div>
				<button class="button button-primary" type="submit">Send sample RSVP confirmation</button>
				<?php wp_nonce_field( 'at_send_sample_rsvp_email', 'at_sample_email_nonce' ); ?>
			</form>
		<?php endif; ?>
		<?php do_action( 'at_gathering_admin_page_sections' ); ?>
	</div>
	<?php
}

function at_gathering_remove_rsvp() {
	$user_id = absint( $_POST['at_rsvp_user_id'] ?? 0 );
	$nonce   = sanitize_text_field( wp_unslash( $_POST['at_remove_rsvp_nonce'] ?? '' ) );
	if ( ! current_user_can( 'manage_options' ) || ! $user_id || ! wp_verify_nonce( $nonce, 'at_remove_rsvp_' . $user_id ) ) {
		wp_die( 'Sorry, that RSVP could not be removed.' );
	}

	$deleted = at_gathering_remove_rsvp_records( $user_id );
	if ( is_wp_error( $deleted ) ) {
		wp_die( 'Sorry, that RSVP could not be removed.' );
	}
	if ( $deleted && function_exists( 'wp_cache_clear_cache' ) ) {
		wp_cache_clear_cache();
	}

	$result = $deleted ? 'removed' : 'not_found';
	wp_safe_redirect( admin_url( 'admin.php?page=at-gathering&at_rsvp=' . $result ) );
	exit;
}

/** Delete the RSVP and its guest reservations together so removed guests can be reassigned. */
function at_gathering_remove_rsvp_records( $user_id ) {
	global $wpdb;
	$user_id = absint( $user_id );
	return at_gathering_transaction(
		function () use ( $wpdb, $user_id ) {
			$assignments_deleted = $wpdb->delete( at_gathering_assignments_table(), array( 'rsvp_user_id' => $user_id ), array( '%d' ) );
			if ( false === $assignments_deleted ) {
				return new WP_Error( 'at_rsvp_remove_failed', 'The party assignments could not be removed.' );
			}
			$rsvp_deleted = $wpdb->delete( at_gathering_table(), array( 'user_id' => $user_id ), array( '%d' ) );
			if ( false === $rsvp_deleted ) {
				return new WP_Error( 'at_rsvp_remove_failed', 'The RSVP could not be removed.' );
			}
			return (bool) $rsvp_deleted;
		}
	);
}

function at_gathering_register_party_rsvps() {
	add_action( 'admin_post_at_rsvp_signin', 'at_gathering_rsvp_signin' );
	add_action( 'admin_post_nopriv_at_rsvp_signin', 'at_gathering_rsvp_signin' );
	add_shortcode( 'at_rsvp', 'at_gathering_rsvp_shortcode' );
	add_shortcode( 'at_rsvp_confirmation', 'at_gathering_rsvp_confirmation_shortcode' );
	add_action( 'admin_post_at_save_rsvp', 'at_gathering_save_rsvp' );
	add_action( 'admin_post_nopriv_at_save_rsvp', 'at_gathering_save_rsvp' );
	add_action( 'admin_post_at_save_topic_subscribe_visibility', 'at_gathering_save_topic_subscribe_visibility' );
	add_action( 'admin_post_at_party_reconcile', 'at_gathering_reconcile_legacy_parties' );
	add_action( 'admin_menu', 'at_gathering_admin_menu' );
	add_action( 'admin_post_at_remove_rsvp', 'at_gathering_remove_rsvp' );
	add_action( 'admin_post_at_party_update', 'at_gathering_admin_update_party' );
	add_action( 'admin_post_at_legacy_owner_link', 'at_gathering_admin_link_legacy_owner' );
	add_action( 'wp_ajax_at_gathering_party_roster_choices', 'at_gathering_party_roster_choices_endpoint' );
	add_action( 'wp_ajax_nopriv_at_gathering_party_roster_choices', 'at_gathering_party_roster_choices_endpoint' );
	add_action( 'wp_ajax_at_gathering_request_party_invitation', 'at_gathering_request_party_invitation_endpoint' );
	add_action( 'wp_ajax_at_gathering_leave_party', 'at_gathering_leave_party_endpoint' );
}
add_action( 'at_gathering_register_party_rsvps', 'at_gathering_register_party_rsvps' );
