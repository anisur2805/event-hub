/**
 * Mobile-friendly QR check-in scanner panel (UF-06).
 *
 * Uses the native browser BarcodeDetector API + rear camera stream when
 * available (Chrome/Edge/Android and browsers exposing BarcodeDetector), with
 * a manual code input that works everywhere. Never depends on external CDNs
 * or third-party QR APIs.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Notice, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import type { ReactElement } from 'react';
import { type RsvpRow } from './types';

interface QrScannerProps {
	restUrl: string;
	nonce: string;
	eventId: number;
	onCheckedIn: ( row: RsvpRow ) => void;
}

interface ScanStatus {
	tone: 'success' | 'warning' | 'error';
	text: string;
}

interface DetectedCode {
	rawValue?: string;
}

interface BarcodeDetectorLike {
	detect: ( source: HTMLVideoElement ) => Promise< DetectedCode[] >;
}

type BarcodeDetectorCtor = new ( options: {
	formats: string[];
} ) => BarcodeDetectorLike;

const SCAN_COOLDOWN_MS = 2500;

export function QrScanner( {
	restUrl,
	nonce,
	eventId,
	onCheckedIn,
}: QrScannerProps ): ReactElement {
	const [ code, setCode ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ cameraActive, setCameraActive ] = useState( false );
	const [ status, setStatus ] = useState< ScanStatus | null >( null );

	const videoRef = useRef< HTMLVideoElement | null >( null );
	const streamRef = useRef< MediaStream | null >( null );
	const rafRef = useRef< number | null >( null );
	const sessionRef = useRef( 0 );
	const abortRef = useRef< AbortController | null >( null );
	const mountedRef = useRef( true );
	const lastScanRef = useRef< { value: string; at: number } >( {
		value: '',
		at: 0,
	} );
	const busyRef = useRef( false );

	const detectorCtor = (
		window as unknown as { BarcodeDetector?: BarcodeDetectorCtor }
	 ).BarcodeDetector;
	const cameraSupported =
		typeof detectorCtor === 'function' &&
		typeof navigator.mediaDevices?.getUserMedia === 'function';

	const stopCamera = (): void => {
		sessionRef.current += 1;
		if ( rafRef.current !== null ) {
			window.cancelAnimationFrame( rafRef.current );
			rafRef.current = null;
		}
		if ( streamRef.current ) {
			streamRef.current.getTracks().forEach( ( t ) => t.stop() );
			streamRef.current = null;
		}
		if ( videoRef.current ) {
			videoRef.current.srcObject = null;
		}
		if ( mountedRef.current ) {
			setCameraActive( false );
		}
	};

	const submitCode = async ( rawCode: string ): Promise< void > => {
		const trimmed = rawCode.trim();
		if ( ! trimmed || busyRef.current ) {
			return;
		}

		const controller = new AbortController();
		abortRef.current = controller;
		busyRef.current = true;
		setBusy( true );
		setStatus( null );

		try {
			const response = await fetch(
				`${ restUrl }event-hub/v1/events/${ eventId }/check-in/qr`,
				{
					method: 'POST',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': nonce,
					},
					body: JSON.stringify( { code: trimmed } ),
					signal: controller.signal,
				}
			);

			const body = ( await response.json().catch( () => null ) ) as {
				alreadyCheckedIn?: boolean;
				rsvp?: RsvpRow;
				message?: string;
			} | null;

			if ( ! mountedRef.current || controller.signal.aborted ) {
				return;
			}

			if ( ! response.ok || ! body?.rsvp ) {
				setStatus( {
					tone: 'error',
					text:
						body?.message ??
						__(
							'Could not check in with that code — please try again.',
							'event-hub'
						),
				} );
				return;
			}

			onCheckedIn( body.rsvp );
			setCode( '' );

			if ( body.alreadyCheckedIn ) {
				setStatus( {
					tone: 'warning',
					text: sprintf(
						/* translators: %s: attendee name. */
						__( 'Already checked in: %s', 'event-hub' ),
						body.rsvp.name
					),
				} );
			} else {
				setStatus( {
					tone: 'success',
					text: sprintf(
						/* translators: %s: attendee name. */
						__( 'Checked in: %s', 'event-hub' ),
						body.rsvp.name
					),
				} );
			}
		} catch {
			if ( ! mountedRef.current || controller.signal.aborted ) {
				return;
			}
			setStatus( {
				tone: 'error',
				text: __(
					'Could not check in with that code — please try again.',
					'event-hub'
				),
			} );
		} finally {
			if ( abortRef.current === controller ) {
				abortRef.current = null;
			}
			busyRef.current = false;
			if ( mountedRef.current ) {
				setBusy( false );
			}
		}
	};

	const startCamera = async (): Promise< void > => {
		if ( ! detectorCtor ) {
			return;
		}
		const session = ++sessionRef.current;
		setStatus( null );

		try {
			const stream = await navigator.mediaDevices.getUserMedia( {
				video: { facingMode: 'environment' },
				audio: false,
			} );

			if ( session !== sessionRef.current || ! mountedRef.current ) {
				stream.getTracks().forEach( ( t ) => t.stop() );
				return;
			}

			streamRef.current = stream;
			setCameraActive( true );

			const video = videoRef.current;
			if ( video ) {
				video.srcObject = stream;
				await video.play();
			}

			if ( session !== sessionRef.current || ! mountedRef.current ) {
				stream.getTracks().forEach( ( t ) => t.stop() );
				if ( streamRef.current === stream ) {
					streamRef.current = null;
				}
				return;
			}

			const detector = new detectorCtor( { formats: [ 'qr_code' ] } );

			const tick = async (): Promise< void > => {
				const el = videoRef.current;
				if (
					session !== sessionRef.current ||
					! el ||
					! streamRef.current
				) {
					return;
				}
				if ( el.readyState >= 2 && ! busyRef.current ) {
					try {
						const hits = await detector.detect( el );
						const value = hits[ 0 ]?.rawValue?.trim() ?? '';
						const now = Date.now();
						if (
							session === sessionRef.current &&
							value &&
							( value !== lastScanRef.current.value ||
								now - lastScanRef.current.at >
									SCAN_COOLDOWN_MS )
						) {
							lastScanRef.current = { value, at: now };
							void submitCode( value );
						}
					} catch {
						// Ignore transient decode errors on blurry frames.
					}
				}
				if ( session === sessionRef.current && streamRef.current ) {
					rafRef.current = window.requestAnimationFrame( () => {
						void tick();
					} );
				}
			};

			rafRef.current = window.requestAnimationFrame( () => {
				void tick();
			} );
		} catch {
			if ( session !== sessionRef.current ) {
				return;
			}
			stopCamera();
			if ( mountedRef.current ) {
				setStatus( {
					tone: 'error',
					text: __(
						'Camera access was denied or unavailable. Enter the code manually below.',
						'event-hub'
					),
				} );
			}
		}
	};

	useEffect( () => {
		mountedRef.current = true;
		return () => {
			mountedRef.current = false;
			abortRef.current?.abort();
			stopCamera();
		};
	}, [] );

	return (
		<div className="event-hub-admin__qr-scanner">
			{ cameraSupported && (
				<div className="event-hub-admin__qr-camera-controls">
					{ ! cameraActive ? (
						<Button
							variant="secondary"
							onClick={ () => void startCamera() }
						>
							{ __( 'Start camera scanner', 'event-hub' ) }
						</Button>
					) : (
						<Button variant="secondary" onClick={ stopCamera }>
							{ __( 'Stop camera', 'event-hub' ) }
						</Button>
					) }
				</div>
			) }
			<video
				ref={ videoRef }
				className="event-hub-admin__qr-video"
				hidden={ ! cameraActive }
				playsInline
				muted
			/>
			<TextControl
				label={ __( 'Check-in code', 'event-hub' ) }
				value={ code }
				onChange={ setCode }
				onKeyDown={ ( e: React.KeyboardEvent< HTMLInputElement > ) => {
					if ( 'Enter' === e.key && ! busy && '' !== code.trim() ) {
						e.preventDefault();
						void submitCode( code );
					}
				} }
				placeholder="EH1:…"
				help={
					cameraSupported
						? __(
								'Scan the attendee QR pass or paste/type the code underneath it.',
								'event-hub'
							)
						: __(
								'Enter the check-in code shown on the attendee pass (camera QR scanning requires a compatible browser over HTTPS).',
								'event-hub'
							)
				}
			/>
			{ status && (
				<Notice
					status={ status.tone }
					isDismissible
					onRemove={ () => setStatus( null ) }
				>
					{ status.text }
				</Notice>
			) }
			<div className="event-hub-admin__compose-actions">
				<Button
					variant="primary"
					disabled={ busy || '' === code.trim() }
					onClick={ () => void submitCode( code ) }
				>
					{ busy
						? __( 'Checking…', 'event-hub' )
						: __( 'Check in', 'event-hub' ) }
				</Button>
			</div>
		</div>
	);
}
