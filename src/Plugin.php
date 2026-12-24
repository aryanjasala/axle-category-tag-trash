<?php
/**
 * Plugin bootstrap.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash;

use AryanX\Axle\CategoryTagTrash\Admin\AttributeView;
use AryanX\Axle\CategoryTagTrash\Admin\DeleteCheck;
use AryanX\Axle\CategoryTagTrash\Admin\FamilyLine;
use AryanX\Axle\CategoryTagTrash\Admin\TermScreen;
use AryanX\Axle\CategoryTagTrash\Admin\ToolsTabs;
use AryanX\Axle\CategoryTagTrash\Admin\TrashPage;
use AryanX\Axle\CategoryTagTrash\Cli\Command;
use AryanX\Axle\CategoryTagTrash\Health\SiteHealth;
use AryanX\Axle\CategoryTagTrash\Integrations\Polylang;
use AryanX\Axle\CategoryTagTrash\Integrations\WooAttributes;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the services once and registers their hooks.
 */
final class Plugin {

	/**
	 * The running instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Trashed terms.
	 *
	 * @var Trash
	 */
	private Trash $trash;

	/**
	 * Puts terms back.
	 *
	 * @var Restorer
	 */
	private Restorer $restorer;

	/**
	 * Purging and emptying.
	 *
	 * @var Purger
	 */
	private Purger $purger;

	/**
	 * Merging terms.
	 *
	 * @var Merger
	 */
	private Merger $merger;

	/**
	 * Old term addresses that redirect.
	 *
	 * @var Redirects
	 */
	private Redirects $redirects;

	/**
	 * Visits to the old addresses of trashed terms.
	 *
	 * @var OldAddresses
	 */
	private OldAddresses $old_addresses;

	/**
	 * Near-duplicate terms.
	 *
	 * @var Duplicates
	 */
	private Duplicates $duplicates;

	/**
	 * Clean-up of unused terms.
	 *
	 * @var Cleanup
	 */
	private Cleanup $cleanup;

	/**
	 * Moving terms to another taxonomy.
	 *
	 * @var Mover
	 */
	private Mover $mover;

	/**
	 * Checkpoints of a taxonomy.
	 *
	 * @var Checkpoints
	 */
	private Checkpoints $checkpoints;

	/**
	 * Starts the plugin. Runs on `plugins_loaded`.
	 */
	public static function boot(): void {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->register();
		}
	}

	/**
	 * The running instance.
	 *
	 * @return Plugin|null
	 */
	public static function instance(): ?Plugin {
		return self::$instance;
	}

	/**
	 * Builds the shared objects.
	 */
	private function __construct() {
		$this->trash    = new Trash( new Settings() );
		$this->restorer = new Restorer( $this->trash );
		$this->purger   = new Purger( $this->trash );
		$this->merger   = new Merger( $this->trash );

		$this->redirects     = new Redirects();
		$this->old_addresses = new OldAddresses( $this->trash, $this->redirects );
		$this->duplicates    = new Duplicates( $this->merger );
		$this->cleanup       = new Cleanup( $this->trash );
		$this->mover         = new Mover( $this->redirects );
		$this->checkpoints   = new Checkpoints( $this->trash );
	}

	/**
	 * Trashed terms, for other plugins.
	 *
	 * @return Trash
	 */
	public function trash(): Trash {
		return $this->trash;
	}

	/**
	 * Restore logic, for other plugins.
	 *
	 * @return Restorer
	 */
	public function restorer(): Restorer {
		return $this->restorer;
	}

	/**
	 * Merging logic, for other plugins.
	 *
	 * @return Merger
	 */
	public function merger(): Merger {
		return $this->merger;
	}

	/**
	 * Near-duplicate terms, for other plugins.
	 *
	 * @return Duplicates
	 */
	public function duplicates(): Duplicates {
		return $this->duplicates;
	}

	/**
	 * Clean-up of unused terms, for other plugins.
	 *
	 * @return Cleanup
	 */
	public function cleanup(): Cleanup {
		return $this->cleanup;
	}

	/**
	 * Moving terms between taxonomies, for other plugins.
	 *
	 * @return Mover
	 */
	public function mover_between_taxonomies(): Mover {
		return $this->mover;
	}

	/**
	 * Redirects, for other plugins.
	 *
	 * @return Redirects
	 */
	public function redirects(): Redirects {
		return $this->redirects;
	}

	/**
	 * Old addresses of trashed terms, for other plugins.
	 *
	 * @return OldAddresses
	 */
	public function old_addresses(): OldAddresses {
		return $this->old_addresses;
	}

	/**
	 * Registers the services.
	 */
	private function register(): void {
		$attributes = new WooAttributes( $this->trash, $this->restorer );
		$view       = new AttributeView( $this->trash, $attributes, $this->restorer );

		$services = array(
			$this->trash,
			$this->restorer,
			new Snapshotter( $this->trash ),
			$this->purger,
			$this->merger,
			$this->checkpoints,
			$this->redirects,
			new HitCounter(),
			$this->old_addresses,
			$this->duplicates,
			new TrashPage( $this->trash, $this->restorer, $this->purger, $this->merger, $this->redirects, $this->old_addresses, new ToolsTabs( $this->cleanup, $this->duplicates, $this->mover, $this->checkpoints ), $view ),
			new TermScreen( $this->trash, $this->restorer ),
			new DeleteCheck( $this->trash, new Usage() ),
			new Abilities( $this->trash, $this->merger ),
			new SiteHealth( $this->trash, $this->merger, $this->old_addresses ),
			new Polylang(),
			$attributes,
			$view,
			new References( new Usage() ),
			new FamilyLine(),
		);

		foreach ( $services as $service ) {
			$service->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'axle-category-tag-trash', new Command( $this->trash, $this->restorer, $this->purger, $this->merger, $this->redirects, $this->old_addresses, $this->cleanup, $this->duplicates, $this->mover, $this->checkpoints, $attributes ) );
		}
	}
}
