<?php
declare( strict_types=1 );

namespace AEWI\RefreshPageLinks;

use MediaWiki\Actions\FormAction;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\Status\Status;

/** Functional confirmation/report fallback if JavaScript is unavailable. */
final class RefreshAction extends FormAction {
	private array $report = [];
	public function getName() { return 'refreshpagelinks'; }
	public function getRestriction() { return 'refreshpagelinks'; }
	public function doesWrites() { return true; }
	protected function getFormFields() {
		$state = Refresher::state( $this->getTitle() ) ?? [ 0, 0 ];
		return [
			'PageId' => [ 'type' => 'hidden', 'default' => $state[0] ],
			'RevisionId' => [ 'type' => 'hidden', 'default' => $state[1] ]
		];
	}
	protected function preText() {
		return Html::element( 'p', [], $this->msg( 'refreshpagelinks-intro' )->text() );
	}
	protected function alterForm( HTMLForm $form ) {
		$form->setSubmitTextMsg( 'refreshpagelinks' );
	}
	public function onSubmit( $data ) {
		$status = Refresher::run( $this->getAuthority(), $this->getTitle(), (int)$data['PageId'], (int)$data['RevisionId'] );
		if ( !$status->isOK() ) { return $status; }
		$this->report = $status->getValue();
		return true;
	}
	public function onSuccess() {
		$out = $this->getOutput();
		$out->addHTML( Html::element( 'p', [], $this->msg( 'refreshpagelinks-' . $this->report['status'] )->text() ) );
		$c = $this->report['categories'] ?? null;
		if ( $c !== null ) {
			$out->addHTML( Html::element( 'p', [], $this->msg( 'refreshpagelinks-count', $c['before'], $c['after'] )->text() ) );
			foreach ( [ 'added', 'removed' ] as $key ) {
				$out->addHTML( Html::element( 'p', [], $this->msg( 'refreshpagelinks-' . $key, $c[$key . 'Count'] )->text() ) );
				$items = '';
				foreach ( $c[$key] as $cat ) { $items .= Html::element( 'li', [], $cat ); }
				$out->addHTML( Html::rawElement( 'ul', [], $items ) );
			}
			if ( $c['addedCount'] > count( $c['added'] ) || $c['removedCount'] > count( $c['removed'] ) ) {
				$out->addHTML( Html::element( 'p', [], $this->msg( 'refreshpagelinks-limit' )->text() ) );
			}
		} elseif ( in_array( $this->report['status'], [ 'confirmed', 'pending' ], true ) ) {
			$out->addHTML( Html::element( 'p', [], $this->msg( 'refreshpagelinks-limit' )->text() ) );
		}
		$out->addHTML( Html::element( 'a', [ 'href' => $this->getTitle()->getLocalURL() ], $this->msg( 'refreshpagelinks-reload' )->text() ) );
	}
}
