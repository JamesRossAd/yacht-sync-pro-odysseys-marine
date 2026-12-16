<?php
	#[AllowDynamicProperties]
	class YachtSyncPro_AdminDashboard_ManualSync {

		const OPTION = 'rai_ys_manual_cli_sync';

		const COMMANDS = array(
			'sync-yachts' => array(
				'label'   => 'Run Full Yacht Sync',
				'confirm' => 'Start a full yacht sync with wp sync-yachts? It runs in the background and can take a long time.',
				'class'   => 'button button-primary',
			),
			'sync-brokerage-only' => array(
				'label'   => 'Run Brokerage Only Sync',
				'confirm' => 'Start a brokerage-only sync with wp sync-brokerage-only? It runs in the background.',
				'class'   => 'button',
			),
		);

		public function add_actions_and_filters() {
			add_action( 'admin_post_ysp_run_wp_cli_sync', array( $this, 'handle_run' ) );
		}

		public function handle_run() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'yacht-sync-pro' ), '', array( 'response' => 403 ) );
			}

			check_admin_referer( 'ysp_run_wp_cli_sync' );

			$command = isset( $_POST['ysp_cli_command'] ) ? sanitize_key( wp_unslash( $_POST['ysp_cli_command'] ) ) : '';
			if ( ! isset( self::COMMANDS[ $command ] ) ) {
				wp_die( esc_html__( 'Unknown sync command.', 'yacht-sync-pro' ), '', array( 'response' => 400 ) );
			}

			if ( $this->is_busy() ) {
				$this->redirect( 'busy', $command );
			}

			$result = $this->launch( $command );
			if ( is_wp_error( $result ) ) {
				$this->redirect( $result->get_error_code(), $command );
			}

			$this->redirect( 'started', $command );
		}

		public function render_panel() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$notice  = isset( $_GET['ysp_cli'] ) ? sanitize_key( wp_unslash( $_GET['ysp_cli'] ) ) : '';
			$notice_command = isset( $_GET['ysp_cli_cmd'] ) ? sanitize_key( wp_unslash( $_GET['ysp_cli_cmd'] ) ) : '';
			$job     = $this->current_job();
			$running = $this->is_busy();

			echo '<h2>' . esc_html__( 'Manual sync', 'yacht-sync-pro' ) . '</h2>';
			echo '<p>' . esc_html__( 'These buttons start the same WP-CLI commands in the background. You can leave this page while a sync runs. Reload to see new log output.', 'yacht-sync-pro' ) . '</p>';

			$this->render_notice( $notice, $notice_command );

			echo '<div style="display:flex;gap:8px;flex-wrap:wrap;margin:12px 0 16px;">';
			foreach ( self::COMMANDS as $command => $meta ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="' . esc_attr( 'return confirm(' . wp_json_encode( $meta['confirm'] ) . ');' ) . '">';
				echo '<input type="hidden" id="' . esc_attr( 'ysp_nonce_' . $command ) . '" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'ysp_run_wp_cli_sync' ) ) . '" />';
				echo '<input type="hidden" name="_wp_http_referer" value="' . esc_attr( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) . '" />';
				echo '<input type="hidden" name="action" value="ysp_run_wp_cli_sync" />';
				echo '<input type="hidden" name="ysp_cli_command" value="' . esc_attr( $command ) . '" />';
				echo '<button type="submit" class="' . esc_attr( $meta['class'] ) . '"' . ( $running ? ' disabled' : '' ) . '>' . esc_html( $meta['label'] ) . '</button>';
				echo '</form>';
			}
			echo '</div>';

			if ( $running ) {
				echo '<p><strong>' . esc_html__( 'A sync is currently running.', 'yacht-sync-pro' ) . '</strong></p>';
			}

			if ( ! empty( $job['command'] ) ) {
				$started = isset( $job['started_at'] ) ? (string) $job['started_at'] : '';
				echo '<p>';
				echo esc_html( sprintf( 'Last started command: wp %s', $job['command'] ) );
				if ( $started !== '' ) {
					echo ' ' . esc_html( sprintf( 'at %s', $started ) );
				}
				if ( ! empty( $job['pid'] ) && $this->pid_is_running( (int) $job['pid'] ) ) {
					echo ' ' . esc_html( sprintf( '(pid %d)', (int) $job['pid'] ) );
				}
				$exit = $this->read_exit_code( $job );
				if ( $exit !== '' && ( empty( $job['pid'] ) || ! $this->pid_is_running( (int) $job['pid'] ) ) ) {
					echo ' ' . esc_html( sprintf( 'Exit status: %s', $exit ) );
				}
				echo '</p>';

				$log = $this->readable_log( isset( $job['log'] ) ? (string) $job['log'] : '' );
				echo '<pre style="max-height:280px;overflow:auto;background:#fff;border:1px solid #c3c4c7;padding:12px;white-space:pre-wrap;">';
				if ( $log === '' ) {
					echo esc_html__( 'Waiting for log output.', 'yacht-sync-pro' );
				} else {
					$tail = $this->tail( $log, 80 );
					echo esc_html( $tail !== '' ? $tail : __( 'Waiting for log output.', 'yacht-sync-pro' ) );
				}
				echo '</pre>';
			}
		}

		private function render_notice( $code, $command ) {
			if ( $code === '' ) {
				return;
			}

			$command_label = isset( self::COMMANDS[ $command ] ) ? 'wp ' . $command : __( 'the sync command', 'yacht-sync-pro' );
			$messages = array(
				'started' => array(
					'success',
					sprintf( 'Started %s in the background.', $command_label ),
				),
				'busy' => array(
					'warning',
					'A yacht sync is already running. Wait for it to finish, then try again.',
				),
				'missing_cli' => array(
					'error',
					sprintf( 'WP-CLI was not found, so %s could not be started. From the site shell, run: %s', $command_label, $command_label ),
				),
				'launch_failed' => array(
					'error',
					'The sync command could not be started. PHP may be blocking shell_exec.',
				),
				'log_dir' => array(
					'error',
					'Could not create a directory for the sync log.',
				),
			);

			if ( ! isset( $messages[ $code ] ) ) {
				return;
			}

			list( $class, $message ) = $messages[ $code ];
			echo '<div class="notice notice-' . esc_attr( $class ) . '"><p>' . esc_html( $message ) . '</p></div>';
		}

		private function redirect( $code, $command ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'        => YachtSyncPro_AdminDashboard_SettingsPanel::SLUG,
						'ysp_cli'     => $code,
						'ysp_cli_cmd' => $command,
					),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		private function launch( $command ) {
			if ( ! $this->shell_available() ) {
				return new WP_Error( 'launch_failed' );
			}

			$argv = $this->cli_argv( $command );
			if ( ! $argv ) {
				return new WP_Error( 'missing_cli' );
			}

			$dir = $this->log_directory();
			if ( is_wp_error( $dir ) ) {
				return $dir;
			}

			$stamp  = gmdate( 'Ymd-His' );
			$log    = $dir . '/' . $command . '-' . $stamp . '.log';
			$exit   = $dir . '/' . $command . '-' . $stamp . '.exit';
			$script = $dir . '/' . $command . '-' . $stamp . '.sh';

			file_put_contents( $log, 'Started ' . gmdate( 'c' ) . ' wp ' . $command . "\n" );

			$body  = "#!/bin/sh\n";
			$body .= 'cd ' . escapeshellarg( untrailingslashit( ABSPATH ) ) . "\n";
			$body .= implode( ' ', array_map( 'escapeshellarg', $argv ) );
			$body .= ' >> ' . escapeshellarg( $log ) . " 2>&1\n";
			$body .= 'echo $? > ' . escapeshellarg( $exit ) . "\n";

			if ( false === file_put_contents( $script, $body ) ) {
				return new WP_Error( 'log_dir' );
			}
			chmod( $script, 0700 );

			$nohup = is_executable( '/usr/bin/nohup' ) ? '/usr/bin/nohup' : 'nohup';
			$sh    = is_executable( '/bin/sh' ) ? '/bin/sh' : 'sh';
			$pid   = trim( (string) shell_exec( $nohup . ' ' . escapeshellarg( $sh ) . ' ' . escapeshellarg( $script ) . ' >/dev/null 2>&1 </dev/null & echo $!' ) );

			if ( ! ctype_digit( $pid ) ) {
				return new WP_Error( 'launch_failed' );
			}

			update_option(
				self::OPTION,
				array(
					'command'    => $command,
					'pid'        => (int) $pid,
					'log'        => $log,
					'exit'       => $exit,
					'script'     => $script,
					'started_at' => current_time( 'mysql' ),
				),
				false
			);

			return (int) $pid;
		}

		private function cli_argv( $command ) {
			$wp = $this->find_wp_binary();
			if ( $wp !== '' ) {
				return array(
					$wp,
					$command,
					'--path=' . untrailingslashit( ABSPATH ),
				);
			}

			$phar = $this->find_wp_phar();
			$php  = $this->php_binary();
			if ( $phar === '' || $php === '' ) {
				return null;
			}

			$argv = array( $php );
			$ini  = php_ini_loaded_file();
			if ( is_string( $ini ) && $ini !== '' && is_readable( $ini ) ) {
				$argv[] = '-c';
				$argv[] = $ini;
			}
			$argv[] = $phar;
			$argv[] = $command;
			$argv[] = '--path=' . untrailingslashit( ABSPATH );

			return $argv;
		}

		private function find_wp_binary() {
			$dirs = array_filter( array_merge( explode( ':', (string) getenv( 'PATH' ) ), array(
				'/usr/local/bin',
				'/opt/homebrew/bin',
				'/usr/bin',
			) ) );

			foreach ( $dirs as $dir ) {
				$candidate = rtrim( $dir, '/' ) . '/wp';
				if ( is_executable( $candidate ) && ! is_dir( $candidate ) ) {
					return $candidate;
				}
			}

			return '';
		}

		private function find_wp_phar() {
			$candidates = array(
				'/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar',
				dirname( ABSPATH ) . '/wp-cli.phar',
				untrailingslashit( ABSPATH ) . '/wp-cli.phar',
			);

			foreach ( $candidates as $candidate ) {
				if ( is_readable( $candidate ) ) {
					return $candidate;
				}
			}

			return '';
		}

		private function php_binary() {
			$binary = PHP_BINARY;
			if ( $this->is_cli_php( $binary ) ) {
				return $binary;
			}

			$candidates = array();
			if ( is_string( $binary ) && $binary !== '' ) {
				$candidates[] = dirname( $binary ) . '/php';
				$candidates[] = dirname( dirname( $binary ) ) . '/bin/php';
			}
			$candidates[] = '/usr/local/bin/php';
			$candidates[] = '/usr/bin/php';

			foreach ( $candidates as $candidate ) {
				if ( $this->is_cli_php( $candidate ) ) {
					return $candidate;
				}
			}

			return '';
		}

		private function is_cli_php( $path ) {
			return is_string( $path ) && $path !== '' && is_executable( $path ) && basename( $path ) === 'php';
		}

		private function shell_available() {
			if ( ! function_exists( 'shell_exec' ) ) {
				return false;
			}
			$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
			return ! in_array( 'shell_exec', $disabled, true );
		}

		private function log_directory() {
			$candidates = array(
				dirname( ABSPATH ) . '/ysp-cli-logs',
				WP_CONTENT_DIR . '/ysp-cli-logs',
			);

			foreach ( $candidates as $dir ) {
				if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
					continue;
				}
				if ( is_writable( $dir ) ) {
					if ( ! file_exists( $dir . '/index.php' ) ) {
						file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
					}
					return $dir;
				}
			}

			return new WP_Error( 'log_dir' );
		}

		private function is_busy() {
			$job = $this->current_job();
			if ( ! empty( $job['pid'] ) && $this->pid_is_running( (int) $job['pid'] ) ) {
				return true;
			}

			$status = get_option( 'rai_ys_sync_run_status' );
			if ( $status !== 'running' ) {
				return false;
			}

			$heartbeat = get_option( 'rai_ys_sync_run_heartbeat_at' );
			$heartbeat_time = $heartbeat ? strtotime( (string) $heartbeat ) : false;
			if ( ! $heartbeat_time ) {
				return false;
			}

			return ( time() - $heartbeat_time ) <= ( 15 * MINUTE_IN_SECONDS );
		}

		private function current_job() {
			$job = get_option( self::OPTION, array() );
			return is_array( $job ) ? $job : array();
		}

		private function pid_is_running( $pid ) {
			if ( $pid <= 0 ) {
				return false;
			}
			if ( function_exists( 'posix_kill' ) ) {
				return posix_kill( $pid, 0 );
			}
			if ( ! $this->shell_available() ) {
				return false;
			}
			$ps  = is_executable( '/bin/ps' ) ? '/bin/ps' : 'ps';
			$out = trim( (string) shell_exec( escapeshellarg( $ps ) . ' -p ' . (int) $pid . ' -o pid=' ) );
			return $out !== '';
		}

		private function read_exit_code( $job ) {
			if ( empty( $job['exit'] ) || ! is_string( $job['exit'] ) ) {
				return '';
			}
			$path = $this->readable_log_path( $job['exit'] );
			if ( $path === '' || ! is_readable( $path ) ) {
				return '';
			}
			return trim( (string) file_get_contents( $path ) );
		}

		private function readable_log( $path ) {
			$real = $this->readable_log_path( $path );
			return ( $real !== '' && is_readable( $real ) ) ? $real : '';
		}

		private function readable_log_path( $path ) {
			if ( ! is_string( $path ) || $path === '' ) {
				return '';
			}
			$real = realpath( $path );
			if ( ! $real ) {
				return '';
			}
			foreach ( array( dirname( ABSPATH ) . '/ysp-cli-logs', WP_CONTENT_DIR . '/ysp-cli-logs' ) as $dir ) {
				$real_dir = realpath( $dir );
				if ( $real_dir && strpos( $real, $real_dir . DIRECTORY_SEPARATOR ) === 0 ) {
					return $real;
				}
			}
			return '';
		}

		private function tail( $path, $lines ) {
			$handle = fopen( $path, 'rb' );
			if ( ! $handle ) {
				return '';
			}

			$buffer = '';
			$chunk  = 8192;
			fseek( $handle, 0, SEEK_END );
			$pos = ftell( $handle );
			$found = 0;

			while ( $pos > 0 && $found <= $lines ) {
				$read = min( $chunk, $pos );
				$pos -= $read;
				fseek( $handle, $pos );
				$buffer = fread( $handle, $read ) . $buffer;
				$found  = substr_count( $buffer, "\n" );
			}
			fclose( $handle );

			$all = explode( "\n", $buffer );
			return implode( "\n", array_slice( $all, -$lines ) );
		}
	}
