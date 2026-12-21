/**
 * Shared Interactivity API store for the `event-hub` namespace.
 *
 * Registered once per page (script module side effects); both the RSVP button
 * and the event list import this module so the store definition stays in one
 * place. PHP seeds global state via wp_interactivity_state( 'event-hub', ... )
 * and renders a context object per wrapper region (see types.ts for the shape).
 */
import { store, getContext } from '@wordpress/interactivity';
import {
	translate as __,
	choosePlural as _n,
	interpolate as sprintf,
} from './i18n';
import { type EventHubStore, type RsvpContext } from './types';

/**
 * Basic RFC-ish email shape check; the server re-validates with sanitize_email().
 * @param value
 */
function isEmail( value: string ): boolean {
	return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( value );
}

interface RestFailure {
	code?: string;
	message?: string;
	counts?: { going: number; waitlist: number };
	data?: {
		status?: number;
		counts?: { going: number; waitlist: number };
		remaining?: number;
		requested?: number;
	};
}

/**
 * Pulls the form-guard hidden inputs (honeypot + time-trap token) from the
 * RSVP region containing `el`. Render_Blocks renders them server-side; the
 * body of every RSVP POST echoes them back for the T15 checks.
 * @param el Trigger element.
 */
function guardFields( el: Element | null ): {
	honeypot: string;
	formToken: string;
} {
	const region = el?.closest( '.event-hub-rsvp' );
	return {
		honeypot:
			(
				region?.querySelector(
					'input[name="event_hub_website"]'
				) as HTMLInputElement | null
			 )?.value ?? '',
		formToken:
			(
				region?.querySelector(
					'input[name="event_hub_form_ts"]'
				) as HTMLInputElement | null
			 )?.value ?? '',
	};
}

const { state } = store< EventHubStore >( 'event-hub', {
	actions: {
		/**
		 * Keep the visitor's name in context as they type.
		 * @param event
		 */
		setName( event: Event ) {
			const input = event.target as HTMLInputElement | null;
			if ( ! input ) {
				return;
			}
			getContext< RsvpContext >().name = input.value;
		},
		/**
		 * Keep the visitor's email in context as they type.
		 * @param event
		 */
		setEmail( event: Event ) {
			const input = event.target as HTMLInputElement | null;
			if ( ! input ) {
				return;
			}
			getContext< RsvpContext >().email = input.value;
		},
		/**
		 * Keep the selected seat count in context (2.3). Server re-clamps to
		 * 1..MAX_GUESTS; the select only offers legal options.
		 * @param event
		 */
		setGuests( event: Event ) {
			const select = event.target as HTMLSelectElement | null;
			if ( ! select ) {
				return;
			}
			getContext< RsvpContext >().guests =
				parseInt( select.value, 10 ) || 1;
		},
		/**
		 * Keep the optional phone in context as they type (DB 1.7.0).
		 * @param event
		 */
		setPhone( event: Event ) {
			const input = event.target as HTMLInputElement | null;
			if ( ! input ) {
				return;
			}
			getContext< RsvpContext >().phone = input.value;
		},
		/**
		 * Keep the optional note in context as they type (DB 1.7.0).
		 * @param event
		 */
		setNote( event: Event ) {
			const input = event.target as HTMLTextAreaElement | null;
			if ( ! input ) {
				return;
			}
			getContext< RsvpContext >().note = input.value;
		},
		*rsvpGoing( event: Event ): Generator< unknown, void, unknown > {
			const el =
				event?.currentTarget instanceof Element
					? event.currentTarget
					: null;
			yield* rsvp( 'going', el );
		},
		*rsvpWaitlist( event: Event ): Generator< unknown, void, unknown > {
			const el =
				event?.currentTarget instanceof Element
					? event.currentTarget
					: null;
			yield* rsvp( 'waitlist', el );
		},
		/**
		 * 5A.1: copies the success panel's manage link. Best-effort with a
		 * visible fallback — on clipboard refusal (insecure origin,
		 * permission denied) the link text is selected so a manual Ctrl/Cmd-C
		 * works; the button never sits dead.
		 * @param event
		 */
		async copyManageLink( event: Event ) {
			event.preventDefault();
			const ctx = getContext< RsvpContext >();
			if ( ! ctx.manageUrl ) {
				return;
			}
			try {
				if ( ! navigator.clipboard ) {
					throw new Error( 'clipboard-unavailable' );
				}
				await navigator.clipboard.writeText( ctx.manageUrl );
				ctx.linkCopied = true;
				ctx.copyLabel = __( 'Copied!' );
			} catch {
				// Clipboard unavailable or refused (insecure origin,
				// permissions): select the link text so the visitor can copy
				// it manually — the click still does something visible.
				const el =
					event?.currentTarget instanceof Element
						? event.currentTarget
						: null;
				const link = el
					?.closest< HTMLElement >( '.event-hub-rsvp__success' )
					?.querySelector< HTMLAnchorElement >(
						'.event-hub-rsvp__success-link'
					);
				if ( link ) {
					const range = document.createRange();
					range.selectNodeContents( link );
					const sel =
						link.ownerDocument.defaultView?.getSelection() ?? null;
					sel?.removeAllRanges();
					sel?.addRange( range );
				}
			}
		},
	},
} );

/**
 * One RSVP POST. Generator so the iAPI runtime restores the correct
 * context scope around every await point.
 * @param status
 * @param triggerEl Button that started the request (scopes guard-field lookup).
 */
function* rsvp(
	status: 'going' | 'waitlist',
	triggerEl: Element | null
): Generator< unknown, void, unknown > {
	const ctx = getContext< RsvpContext >();
	const name = ( ctx.name ?? '' ).trim();

	if ( ! name ) {
		ctx.feedback = __( 'Please enter your name.' );
		return;
	}
	const email = ( ctx.email ?? '' ).trim();
	if ( ! isEmail( email ) ) {
		ctx.feedback = __( 'Please enter a valid email address.' );
		return;
	}
	if ( ctx.mine !== null ) {
		ctx.feedback = __( "You're already registered." );
		return;
	}

	ctx.busy = true;
	ctx.feedback = '';
	try {
		const response = ( yield fetch( `${ state.restUrl }event-hub/v1/rsvp`, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': state.nonce,
			},
			body: JSON.stringify( {
				eventId: ctx.eventId,
				name,
				email,
				status,
				guests: ctx.guests ?? 1,
				phone: ( ctx.phone ?? '' ).trim(),
				note: ( ctx.note ?? '' ).trim(),
				...guardFields( triggerEl ),
			} ),
		} ) ) as Response;

		const body = ( yield response.json() ) as
			| {
					rsvp: { status: 'going' | 'waitlist' };
					counts?: { going: number; waitlist: number };
			  }
			| RestFailure;

		if ( response.ok && 'rsvp' in body && body.rsvp ) {
			ctx.mine = body.rsvp.status;
			if ( body.counts ) {
				ctx.counts = body.counts;
				syncCountText( ctx );
				if ( null !== ctx.capacity ) {
					ctx.full = body.counts.going >= ctx.capacity;
				}
			}
			ctx.feedback =
				body.rsvp.status === 'going'
					? __( 'You are registered.' )
					: __( 'You are on the waitlist.' );

			// 5A.1: the creator's one-time manage credential rides the 201.
			// Building the URL client-side keeps the raw token out of the
			// server-rendered markup entirely; with confirmations off this
			// panel is the ONLY channel to the manage page.
			const token =
				'manageToken' in body && typeof body.manageToken === 'string'
					? body.manageToken
					: '';
			if ( token ) {
				ctx.manageUrl = `${ window.location.origin }${
					window.location.pathname
				}?eh_manage=${ encodeURIComponent( token ) }`;
				// The success panel is titled by successTitle; the inline
				// feedback line is silenced so the message isn't doubled.
				ctx.successTitle = ctx.feedback;
				ctx.feedback = '';
			}
			return;
		}

		const failure = body as RestFailure;
		const counts = failure.data?.counts ?? failure.counts;
		if ( counts ) {
			ctx.counts = counts;
			syncCountText( ctx );
			if ( null !== ctx.capacity ) {
				ctx.full = counts.going >= ctx.capacity;
			}
		}
		switch ( failure.code ) {
			case 'eh_capacity_full':
				ctx.feedback = __( 'This event is full — join the waitlist.' );
				break;
			case 'eh_insufficient_seats': {
				const remaining = failure.data?.remaining;
				ctx.feedback =
					typeof remaining === 'number' && remaining > 0
						? sprintf(
								/* translators: %d: number of remaining seats. */
								_n(
									'Only %d seat remains — reduce your party size or join the waitlist.',
									'Only %d seats remain — reduce your party size or join the waitlist.',
									remaining
								),
								remaining
							)
						: __(
								'Not enough seats remain — reduce your party size or join the waitlist.'
							);
				break;
			}
			case 'eh_duplicate':
				ctx.mine = 'going';
				ctx.feedback = __( "You're already registered." );
				break;
			case 'eh_rate_limited':
				ctx.feedback = __(
					'Too many attempts — try again in a few minutes.'
				);
				break;
			case 'eh_honeypot':
			case 'eh_form_token':
				ctx.feedback = __(
					'This RSVP form has expired — please reload the page and try again.'
				);
				break;
			case 'eh_event_passed':
				ctx.feedback = __( 'This event has already taken place.' );
				break;
			case 'eh_event_cancelled':
				ctx.feedback = __( 'This event has been cancelled.' );
				break;
			case 'eh_rsvp_closed':
				ctx.feedback = __( 'RSVPs are closed.' );
				break;
			case 'eh_rsvp_not_open':
				ctx.feedback = __( 'RSVPs have not opened yet.' );
				break;
			default:
				ctx.feedback = __( 'Something went wrong — please try again.' );
		}
	} catch {
		ctx.feedback = __( 'Something went wrong — please try again.' );
	} finally {
		ctx.busy = false;
	}
}

/**
 * Rebuilds context.countText from context.counts — the client-side twin of
 * PHP Render_Blocks::count_text(), same vocabulary, same past rule. Called
 * after every response that carries fresh counts (success and failure), so
 * the line can never drift from the server numbers (user-reported bug:
 * waitlist signup left the old "2 going · 0 waitlisted" or a waitlist-blind
 * "N people going").
 *
 * @param ctx The RSVP region context.
 */
function syncCountText( ctx: RsvpContext ): void {
	const { going, waitlist } = ctx.counts;

	if ( ctx.past && going < 1 && waitlist < 1 ) {
		ctx.countText = '';
		return;
	}

	if ( going < 1 && waitlist < 1 ) {
		ctx.countText = __( 'Be the first to RSVP.' );
		return;
	}

	// Waitlist counts SEATS (§2.3): say seats, not people.
	ctx.countText = sprintf(
		/* translators: 1: number going, 2: number of waitlisted seats. */
		_n(
			'%1$s going · %2$s seat waitlisted',
			'%1$s going · %2$s seats waitlisted',
			waitlist
		),
		String( going ),
		String( waitlist )
	);
}
