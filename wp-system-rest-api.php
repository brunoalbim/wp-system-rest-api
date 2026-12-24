<?php
/**
 * Plugin Name: WP System REST API
 * Plugin URI: https://github.com/brunoalbim/wp-system-rest-api
 * Description: Exibe informações do sistema WordPress via REST API protegida por autenticação. Inclui integração com UpdraftPlus para visibilidade de backups.
 * Version: 0.6.0
 * Author: Bruno Albim
 * Author URI: https://github.com/brunoalbim
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wp-system-rest-api
 * Requires at least: 5.6
 * Requires PHP: 7.4
 * Update URI: https://github.com/brunoalbim/wp-system-rest-api
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/vendor/plugin-update-checker/plugin-update-checker.php';

use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

class WP_System_REST_API {

    const API_NAMESPACE = 'wp-system/v1';

    // Capacidade exigida para ler as rotas: administradores (filtro wp_system_rest_api_capability).
    const DEFAULT_CAPABILITY = 'manage_options';

    public function __construct() {
        add_action( 'rest_api_init', array( $this, 'register_routes' ) );
        // Criado em toda requisição, não só no wp-admin: o cron do Plugin Update Checker e a
        // atualização automática do WordPress (que roda no cron) dependem dos ganchos dele.
        $this->register_update_checker();
    }

    public function register_update_checker() {
        $update_checker = PucFactory::buildUpdateChecker(
            'https://github.com/brunoalbim/wp-system-rest-api/',
            __FILE__,
            'wp-system-rest-api'
        );

        $update_checker->getVcsApi()->enableReleaseAssets();
    }

    public function register_routes() {
        register_rest_route(
            self::API_NAMESPACE,
            '/info',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this, 'handle_system_info_request' ),
                'permission_callback' => array( $this, 'check_permission' ),
            )
        );

        register_rest_route(
            self::API_NAMESPACE,
            '/backup',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this, 'handle_backup_request' ),
                'permission_callback' => array( $this, 'check_permission' ),
            )
        );
    }

    public function check_permission( $request = null ) {
        if ( ! is_user_logged_in() ) {
            return new WP_Error(
                'rest_forbidden',
                __( 'Você precisa estar autenticado para acessar este endpoint.', 'wp-system-rest-api' ),
                array( 'status' => 401 )
            );
        }

        /**
         * Capacidade exigida para ler /info e /backup. Padrão: manage_options (administradores).
         * Uma integração que usa outro perfil pode trocar, por exemplo:
         * add_filter( 'wp_system_rest_api_capability', function () { return 'edit_pages'; } );
         *
         * @param string               $capability Capacidade exigida.
         * @param WP_REST_Request|null $request    Requisição atual.
         */
        $capability = apply_filters( 'wp_system_rest_api_capability', self::DEFAULT_CAPABILITY, $request );
        if ( ! is_string( $capability ) || '' === $capability ) {
            $capability = self::DEFAULT_CAPABILITY;
        }

        if ( ! current_user_can( $capability ) ) {
            return new WP_Error(
                'rest_forbidden',
                __( 'Você não tem permissão para acessar este recurso.', 'wp-system-rest-api' ),
                array( 'status' => 403 )
            );
        }

        return true;
    }

    // -------------------------------------------------------------------------
    // Endpoint /info (existente)
    // -------------------------------------------------------------------------

    public function handle_system_info_request( $request ) {
        try {
            $system_data = array(
                'wordpress_version' => $this->get_wordpress_version(),
                'php_version'       => $this->get_php_version(),
                'theme'             => $this->get_theme_info(),
                'plugins'           => $this->get_plugins_info(),
                'mu_plugins'        => $this->get_mu_plugins_info(),
            );

            $system_data['timestamp']     = current_time( 'mysql' );
            $system_data['timestamp_gmt'] = current_time( 'mysql', true );

            return rest_ensure_response( $system_data );

        } catch ( Exception $e ) {
            return new WP_Error(
                'system_info_error',
                sprintf( __( 'Erro ao coletar informações do sistema: %s', 'wp-system-rest-api' ), $e->getMessage() ),
                array( 'status' => 500 )
            );
        }
    }

    private function get_wordpress_version() {
        $current_version = get_bloginfo( 'version' );
        $update_core     = get_site_transient( 'update_core' );

        $update_available = false;
        $latest_version   = $current_version;

        if ( $update_core && ! empty( $update_core->updates ) ) {
            foreach ( $update_core->updates as $update ) {
                if ( $update->response === 'upgrade' ) {
                    $update_available = true;
                    $latest_version   = $update->version;
                    break;
                }
            }
        }

        return array(
            'version'          => $current_version,
            'update_available' => $update_available,
            'latest_version'   => $latest_version,
        );
    }

    private function get_php_version() {
        return phpversion();
    }

    private function get_theme_info() {
        $theme         = wp_get_theme();
        $theme_updates = get_site_transient( 'update_themes' );
        $stylesheet    = get_stylesheet();

        $update_available = false;
        $latest_version   = $theme->get( 'Version' );

        if ( isset( $theme_updates->response[ $stylesheet ] ) ) {
            $update_available = true;
            $latest_version   = $theme_updates->response[ $stylesheet ]['new_version'];
        }

        return array(
            'name'             => $theme->get( 'Name' ),
            'version'          => $theme->get( 'Version' ),
            'update_available' => $update_available,
            'latest_version'   => $latest_version,
            'author'           => $theme->get( 'Author' ),
            'template'         => $theme->get_template(),
            'stylesheet'       => $theme->get_stylesheet(),
        );
    }

    private function get_plugins_info() {
        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $all_plugins    = get_plugins();
        $plugin_updates = get_site_transient( 'update_plugins' );
        $plugins_data   = array();

        foreach ( $all_plugins as $plugin_path => $plugin_info ) {
            $is_active        = is_plugin_active( $plugin_path );
            $update_available = false;
            $latest_version   = $plugin_info['Version'];

            if ( isset( $plugin_updates->response[ $plugin_path ] ) ) {
                $update_available = true;
                $latest_version   = $plugin_updates->response[ $plugin_path ]->new_version;
            }

            $plugins_data[] = array(
                'file'             => $plugin_path,
                'name'             => $plugin_info['Name'],
                'version'          => $plugin_info['Version'],
                'active'           => $is_active,
                'update_available' => $update_available,
                'latest_version'   => $latest_version,
                'author'           => strip_tags( $plugin_info['Author'] ),
                'description'      => strip_tags( $plugin_info['Description'] ),
                'plugin_uri'       => $plugin_info['PluginURI'],
            );
        }

        return $plugins_data;
    }

    /**
     * Plugins obrigatórios (wp-content/mu-plugins): sempre ativos, sem atualização pelo painel.
     */
    private function get_mu_plugins_info() {
        if ( ! function_exists( 'get_mu_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $mu_plugins = array();
        foreach ( get_mu_plugins() as $plugin_path => $plugin_info ) {
            $mu_plugins[] = array(
                'file'    => $plugin_path,
                'name'    => $plugin_info['Name'] !== '' ? $plugin_info['Name'] : $plugin_path,
                'version' => $plugin_info['Version'],
                'author'  => strip_tags( $plugin_info['Author'] ),
            );
        }

        return $mu_plugins;
    }

    // -------------------------------------------------------------------------
    // Endpoint /backup (lê dados do UpdraftPlus via opções do plugin)
    // -------------------------------------------------------------------------

    // Teto de entradas devolvidas no histórico (o UpdraftPlus só guarda o que a retenção mantém)
    const BACKUP_HISTORY_LIMIT = 100;

    // SHA1 e SHA256 de um arquivo vazio: checksum assim não comprova conteúdo
    const EMPTY_SHA1   = 'da39a3ee5e6b4b0d3255bfef95601890afd80709';
    const EMPTY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    public function handle_backup_request( $request ) {
        try {
            if ( ! $this->is_updraftplus_active() ) {
                // Diferencia "desativado" (arquivos ainda no site) de "removido/nunca instalado"
                return rest_ensure_response( array(
                    'updraftplus_active'    => false,
                    'updraftplus_installed' => $this->is_updraftplus_installed(),
                ) );
            }

            $version    = $this->get_updraftplus_version();
            $schedule   = $this->get_updraftplus_schedule();
            $last_job   = $this->get_updraftplus_last_job();
            $all        = $this->get_updraftplus_history( $last_job );
            $history    = array_slice( $all, 0, self::BACKUP_HISTORY_LIMIT );
            $s3_storage = $this->get_s3_storage_info();

            $last_backup = ! empty( $history ) ? $history[0] : array(
                'status'           => 'never',
                'timestamp'        => null,
                'duration_seconds' => null,
                'nonce'            => null,
                'label'            => null,
                'autobackup'       => false,
                'components'       => array(),
                'files'            => array(),
                'error'            => null,
            );

            return rest_ensure_response( array(
                'updraftplus_active'    => true,
                'updraftplus_installed' => true,
                'updraftplus_version'   => $version,
                'schedule'            => $schedule,
                'storage'             => $s3_storage,
                'last_job'            => $last_job,
                'last_backup'         => $last_backup,
                'history'             => $history,
                'history_total'       => count( $all ),
            ) );

        } catch ( Exception $e ) {
            return new WP_Error(
                'backup_info_error',
                sprintf( __( 'Erro ao coletar informações de backup: %s', 'wp-system-rest-api' ), $e->getMessage() ),
                array( 'status' => 500 )
            );
        }
    }

    /**
     * Lê uma opção do UpdraftPlus pelo helper do próprio plugin (que trata multisite),
     * com get_option como alternativa.
     */
    private function get_updraft_option( $name, $default = null ) {
        if ( class_exists( 'UpdraftPlus_Options' ) && method_exists( 'UpdraftPlus_Options', 'get_updraft_option' ) ) {
            return UpdraftPlus_Options::get_updraft_option( $name, $default );
        }
        return get_option( $name, $default );
    }

    /**
     * Lê uma opção do UpdraftPlus direto do banco, sem o cache de objetos.
     *
     * Com cache de objetos persistente (LiteSpeed, Redis, Memcached), a cópia em cache do
     * histórico pode ficar dias desatualizada: o backup roda em segundo plano e nem toda
     * gravação chega ao cache. O próprio UpdraftPlus lê o histórico do banco pelo mesmo
     * motivo (UpdraftPlus_Backup_History::always_get_from_db). Sem registro no banco,
     * volta para a leitura normal.
     */
    private function get_updraft_option_fresh( $name, $default = null ) {
        global $wpdb;

        if ( is_multisite() ) {
            $raw = $wpdb->get_var( $wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d LIMIT 1",
                $name,
                get_current_network_id()
            ) );
        } else {
            $raw = $wpdb->get_var( $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
                $name
            ) );
        }

        if ( null === $raw ) {
            return $this->get_updraft_option( $name, $default );
        }

        // Mesmo filtro que UpdraftPlus_Options::get_updraft_option aplica
        return apply_filters( 'updraftplus_get_option', maybe_unserialize( $raw ), $name, $default );
    }

    // Variantes do UpdraftPlus (gratuita e premium)
    const UPDRAFTPLUS_SLUGS = array(
        'updraftplus/updraftplus.php',
        'updraftplus-premium/updraftplus.php',
    );

    private function is_updraftplus_installed() {
        foreach ( self::UPDRAFTPLUS_SLUGS as $slug ) {
            if ( file_exists( WP_PLUGIN_DIR . '/' . $slug ) ) {
                return true;
            }
        }
        return false;
    }

    private function is_updraftplus_active() {
        if ( ! function_exists( 'is_plugin_active' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        // Verificar se qualquer variante do UpdraftPlus está ativa
        foreach ( self::UPDRAFTPLUS_SLUGS as $slug ) {
            if ( is_plugin_active( $slug ) ) {
                return true;
            }
        }
        return false;
    }

    private function get_updraftplus_version() {
        if ( defined( 'UPDRAFTPLUS_VERSION' ) ) {
            return UPDRAFTPLUS_VERSION;
        }
        // Fallback: buscar via dados do plugin
        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugins = get_plugins();
        foreach ( $plugins as $path => $info ) {
            if ( strpos( $path, 'updraftplus' ) !== false ) {
                return $info['Version'];
            }
        }
        return null;
    }

    private function get_s3_storage_info() {
        $raw = $this->get_updraft_option( 'updraft_s3generic', null );

        if ( empty( $raw ) ) {
            return null;
        }

        $config = is_array( $raw ) ? $raw : maybe_unserialize( $raw );

        if ( ! is_array( $config ) ) {
            return null;
        }

        // Estrutura: { version, settings: { <hash>: { path, endpoint, ... } } }
        $settings = isset( $config['settings'] ) && is_array( $config['settings'] )
            ? $config['settings']
            : null;

        // Sem wrapper "settings" — estrutura plana (versões antigas)
        if ( $settings === null ) {
            $settings = array( $config );
        }

        // Pegar a primeira entrada ativa (instance_enabled = 1) ou a primeira disponível
        $entry = null;
        foreach ( $settings as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            if ( ! empty( $item['instance_enabled'] ) ) {
                $entry = $item;
                break;
            }
            if ( $entry === null ) {
                $entry = $item; // fallback: primeira entrada mesmo sem instance_enabled
            }
        }

        if ( $entry === null || ! isset( $entry['path'] ) ) {
            return null;
        }

        return array(
            'path' => trim( $entry['path'], '/' ),
        );
    }

    /**
     * Entidades de arquivos que o UpdraftPlus sabe copiar (plugins, themes, uploads,
     * mu-plugins, others e as de addons, como wpcore e more).
     */
    private function get_file_entities() {
        $entities = array( 'plugins', 'themes', 'uploads', 'mu-plugins', 'others' );

        global $updraftplus;
        if ( is_object( $updraftplus ) && method_exists( $updraftplus, 'get_backupable_file_entities' ) ) {
            $backupable = $updraftplus->get_backupable_file_entities( true );
            if ( is_array( $backupable ) && ! empty( $backupable ) ) {
                $entities = array_keys( $backupable );
            }
        }

        return array_values( array_unique( array_merge( $entities, array( 'wpcore', 'more' ) ) ) );
    }

    private function get_updraftplus_schedule() {
        $files_schedule = $this->get_updraft_option( 'updraft_interval', 'manual' );
        $db_schedule    = $this->get_updraft_option( 'updraft_interval_database', 'manual' );

        // Componentes de arquivos marcados para entrar no backup (padrão do UpdraftPlus: incluído)
        $included = array();
        foreach ( $this->get_file_entities() as $entity ) {
            if ( in_array( $entity, array( 'wpcore', 'more' ), true ) && ! $this->entity_is_backupable( $entity ) ) {
                continue;
            }
            $default             = apply_filters( "updraftplus_defaultoption_include_$entity", true );
            $included[ $entity ] = (bool) $this->get_updraft_option( "updraft_include_$entity", $default );
        }

        $retain_files = $this->get_updraft_option( 'updraft_retain', 2 );
        $retain_files = is_numeric( $retain_files ) ? (int) $retain_files : null;
        $retain_db    = $this->get_updraft_option( 'updraft_retain_db', $retain_files );
        $retain_db    = is_numeric( $retain_db ) ? (int) $retain_db : $retain_files;

        return array(
            'files'    => is_string( $files_schedule ) && $files_schedule !== '' ? $files_schedule : 'manual',
            'database' => is_string( $db_schedule ) && $db_schedule !== '' ? $db_schedule : 'manual',
            'included' => $included,
            'retain'   => array(
                'files'    => $retain_files,
                'database' => $retain_db,
            ),
        );
    }

    private function entity_is_backupable( $entity ) {
        global $updraftplus;
        if ( is_object( $updraftplus ) && method_exists( $updraftplus, 'get_backupable_file_entities' ) ) {
            $backupable = $updraftplus->get_backupable_file_entities( true );
            return is_array( $backupable ) && isset( $backupable[ $entity ] );
        }
        return false;
    }

    /**
     * Resultado do último job (opção updraft_last_backup): sucesso, erros e avisos.
     */
    private function get_updraftplus_last_job() {
        $raw = $this->get_updraft_option_fresh( 'updraft_last_backup', array() );

        if ( ! is_array( $raw ) || empty( $raw['backup_time'] ) ) {
            return null;
        }

        $errors   = array();
        $warnings = array();

        if ( ! empty( $raw['errors'] ) && is_array( $raw['errors'] ) ) {
            foreach ( $raw['errors'] as $err ) {
                if ( is_wp_error( $err ) ) {
                    foreach ( $err->get_error_messages() as $msg ) {
                        $errors[] = wp_strip_all_tags( (string) $msg );
                    }
                } elseif ( is_array( $err ) && isset( $err['message'] ) ) {
                    $level = isset( $err['level'] ) ? $err['level'] : 'error';
                    if ( 'warning' === $level ) {
                        $warnings[] = wp_strip_all_tags( (string) $err['message'] );
                    } elseif ( 'error' === $level ) {
                        $errors[] = wp_strip_all_tags( (string) $err['message'] );
                    }
                } elseif ( is_string( $err ) ) {
                    $errors[] = wp_strip_all_tags( $err );
                }
            }
        }

        return array(
            'timestamp' => gmdate( 'Y-m-d\TH:i:s\Z', (int) $raw['backup_time'] ),
            'nonce'     => isset( $raw['backup_nonce'] ) ? (string) $raw['backup_nonce'] : null,
            'success'   => ! empty( $raw['success'] ),
            'errors'    => array_values( array_unique( $errors ) ),
            'warnings'  => array_values( array_unique( $warnings ) ),
        );
    }

    private function get_updraftplus_history( $last_job ) {
        // O UpdraftPlus armazena o histórico (o que a retenção mantém) nesta chave
        $raw_history = $this->get_updraft_option_fresh( 'updraft_backup_history', array() );

        if ( ! is_array( $raw_history ) || empty( $raw_history ) ) {
            return array();
        }

        $file_entities = $this->get_file_entities();
        $history       = array();

        // Cada entrada é indexada pelo timestamp Unix do backup
        foreach ( $raw_history as $timestamp => $backup_data ) {
            if ( ! is_array( $backup_data ) || ! is_numeric( $timestamp ) ) {
                continue;
            }

            $entry = $this->parse_backup_entry( (int) $timestamp, $backup_data, $file_entities, $last_job );
            if ( $entry ) {
                $history[] = $entry;
            }
        }

        // Ordenar do mais recente para o mais antigo
        usort( $history, function( $a, $b ) {
            return $b['_ts'] - $a['_ts'];
        } );

        foreach ( $history as &$item ) {
            unset( $item['_ts'] );
        }
        unset( $item );

        return $history;
    }

    /**
     * Tipo exibido para cada entidade: db = banco principal, db1..N = bancos externos.
     */
    private function entity_type( $entity ) {
        if ( 'db' === $entity ) {
            return 'database';
        }
        if ( preg_match( '/^db\d+$/', $entity ) ) {
            return 'database-extra';
        }
        return $entity;
    }

    private function parse_backup_entry( $timestamp, $backup_data, $file_entities, $last_job ) {
        $files      = array();
        $components = array();
        $has_err    = false;
        $error      = null;

        // Entidades presentes: bancos (db, db1, db2...) e entidades de arquivos conhecidas
        $entities = array();
        foreach ( array_keys( $backup_data ) as $key ) {
            if ( ! is_string( $key ) || '-size' === substr( $key, -5 ) ) {
                continue;
            }
            if ( preg_match( '/^db\d*$/', $key ) || in_array( $key, $file_entities, true ) ) {
                $entities[] = $key;
            }
        }

        // Nomes de arquivos já enviados ao remoto (gravados pelo UpdraftPlus após upload)
        $remote_sent = array();
        if ( ! empty( $backup_data['remote_sent'] ) && is_array( $backup_data['remote_sent'] ) ) {
            foreach ( $backup_data['remote_sent'] as $sent_files ) {
                if ( is_array( $sent_files ) ) {
                    $remote_sent = array_merge( $remote_sent, $sent_files );
                } elseif ( is_string( $sent_files ) ) {
                    $remote_sent[] = $sent_files;
                }
            }
        }

        $checksums = isset( $backup_data['checksums'] ) && is_array( $backup_data['checksums'] ) ? $backup_data['checksums'] : array();

        foreach ( $entities as $entity ) {
            if ( empty( $backup_data[ $entity ] ) ) {
                continue;
            }

            $component_files = is_array( $backup_data[ $entity ] )
                ? $backup_data[ $entity ]
                : array( $backup_data[ $entity ] );

            $type = $this->entity_type( $entity );

            foreach ( $component_files as $findex => $filename ) {
                if ( ! is_string( $filename ) || '' === $filename ) {
                    continue;
                }
                $findex = is_numeric( $findex ) ? (int) $findex : 0;

                $local_path    = trailingslashit( WP_CONTENT_DIR ) . 'updraft/' . $filename;
                $exists_local  = file_exists( $local_path );
                $exists_remote = in_array( $filename, $remote_sent, true );

                // Tamanho pela posição do arquivo: índice 0 = "{entidade}-size", índice N = "{entidade}N-size".
                // Sem a chave e sem o arquivo local, o tamanho é desconhecido (null), nunca 0.
                $size_key = ( 0 === $findex ) ? $entity . '-size' : $entity . $findex . '-size';
                $size     = null;
                if ( isset( $backup_data[ $size_key ] ) && is_numeric( $backup_data[ $size_key ] ) ) {
                    $size = (int) $backup_data[ $size_key ];
                } elseif ( $exists_local ) {
                    $size = (int) filesize( $local_path );
                }

                // Checksum do arquivo (chave "{entidade}{índice}"); o de arquivo vazio não conta
                $has_checksum = false;
                $ckey         = $entity . $findex;
                foreach ( array( 'sha1', 'sha256' ) as $algo ) {
                    foreach ( array( $ckey, $ckey . '.crypt' ) as $key ) {
                        if ( empty( $checksums[ $algo ][ $key ] ) || ! is_string( $checksums[ $algo ][ $key ] ) ) {
                            continue;
                        }
                        $value = strtolower( $checksums[ $algo ][ $key ] );
                        if ( self::EMPTY_SHA1 !== $value && self::EMPTY_SHA256 !== $value ) {
                            $has_checksum = true;
                        }
                    }
                }

                // Determinar localização do arquivo
                if ( $exists_local && $exists_remote ) {
                    $storage = 'both';
                } elseif ( $exists_local ) {
                    $storage = 'local';
                } else {
                    // Enviado ao remoto, ou registrado no histórico sem cópia local = remoto
                    $storage = 's3';
                }

                $files[] = array(
                    'type'         => $type,
                    'entity'       => $entity,
                    'filename'     => $filename,
                    'size_bytes'   => $size,
                    'storage'      => $storage,
                    'has_checksum' => $has_checksum,
                );

                if ( ! in_array( $type, $components, true ) ) {
                    $components[] = $type;
                }
            }
        }

        // Erros gravados junto da entrada (versões antigas do UpdraftPlus)
        if ( ! empty( $backup_data['jobdata'] ) ) {
            $jobdata = maybe_unserialize( $backup_data['jobdata'] );
            if ( is_array( $jobdata ) && ! empty( $jobdata['last_error'] ) ) {
                $has_err = true;
                $error   = $jobdata['last_error'];
            }
        }

        // Erros do último job (updraft_last_backup), quando ele corresponde a esta entrada
        $nonce = isset( $backup_data['nonce'] ) ? (string) $backup_data['nonce'] : null;
        if ( is_array( $last_job ) && ! $last_job['success'] && ! empty( $last_job['errors'] ) ) {
            $job_ts  = strtotime( $last_job['timestamp'] );
            $matches = ( $job_ts && $job_ts === $timestamp ) || ( $nonce && $last_job['nonce'] === $nonce );
            if ( $matches ) {
                $has_err = true;
                $error   = $error ? $error : implode( ' | ', array_slice( $last_job['errors'], 0, 3 ) );
            }
        }

        // Determinar status
        if ( $has_err ) {
            $status = 'failed';
        } elseif ( $nonce && empty( $files ) ) {
            // Backup iniciado mas sem arquivos registrados = pode estar rodando
            $status = 'running';
        } elseif ( ! empty( $files ) ) {
            $status = 'success';
        } else {
            $status = 'failed';
        }

        // Calcular duração se disponível via jobdata
        $duration = null;
        if ( ! empty( $backup_data['jobdata'] ) ) {
            $jobdata = maybe_unserialize( $backup_data['jobdata'] );
            if ( is_array( $jobdata ) ) {
                $start = isset( $jobdata['job_time_ms'] ) ? (float) $jobdata['job_time_ms'] / 1000 : null;
                $end   = isset( $jobdata['time_last_success_no_warnings_or_errors'] )
                    ? (float) $jobdata['time_last_success_no_warnings_or_errors']
                    : null;
                if ( $start && $end && $end > $start ) {
                    $duration = (int) round( $end - $start );
                }
            }
        }

        return array(
            '_ts'              => $timestamp,
            'status'           => $status,
            'timestamp'        => gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ),
            'duration_seconds' => $duration,
            'nonce'            => $nonce,
            'label'            => isset( $backup_data['label'] ) && is_string( $backup_data['label'] ) ? $backup_data['label'] : null,
            'autobackup'       => ! empty( $backup_data['autobackup'] ),
            'components'       => $components,
            'files'            => $files,
            'error'            => $error,
        );
    }
}

function wp_system_rest_api_init() {
    new WP_System_REST_API();
}
add_action( 'plugins_loaded', 'wp_system_rest_api_init' );
