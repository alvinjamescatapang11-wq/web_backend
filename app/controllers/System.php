<?php
defined('PREVENT_DIRECT_ACCESS') OR exit('No direct script access allowed');

class System extends Controller
{
    public function migrate()
    {
        $this->require_cli();
        $this->require_database_configuration();
        $this->call->library('migration');
        $this->migration->migrate();
    }

    public function seed_admin()
    {
        $this->require_cli();
        $this->require_database_configuration();
        $this->call->library('agritrack_seeder');
        $result = $this->agritrack_seeder->create_cao_admin();
        echo $result['message'] . PHP_EOL;
    }

    public function send_mail()
    {
        $this->require_cli();
        $this->require_database_configuration();
        $this->call->model('Mail_outbox_model');
        $result = $this->Mail_outbox_model->send_pending();
        echo 'Sent: ' . $result['sent'] . '; failed/retried: ' . $result['failed'] . PHP_EOL;
    }

    /**
     * HTTP trigger for the mail worker, for hosts without scheduled jobs
     * (for example Render's free plan). An external scheduler such as
     * cron-job.org calls POST /api/system/send-mail with the header
     * "X-Worker-Secret: <MAIL_WORKER_SECRET>". Without a configured secret
     * of at least 32 characters the endpoint stays disabled (404).
     */
    public function send_mail_http()
    {
        require_once APP_DIR . 'libraries/Api_response.php';
        $secret = getenv('MAIL_WORKER_SECRET') ?: '';
        if (strlen($secret) < 32) {
            http_response_code(404);
            exit;
        }
        $provided = isset($_SERVER['HTTP_X_WORKER_SECRET']) ? (string) $_SERVER['HTTP_X_WORKER_SECRET'] : '';
        if (!hash_equals($secret, $provided)) {
            (new Api_response())->error('forbidden', 'Invalid worker secret.', 403);
        }
        if (
            (getenv('DB_HOST') ?: '') === '' ||
            (getenv('DB_USERNAME') ?: '') === '' ||
            (getenv('DB_NAME') ?: '') === ''
        ) {
            (new Api_response())->error('database_not_configured', 'The backend database is not configured.', 503);
        }

        $this->call->model('Mail_outbox_model');
        try {
            $result = $this->Mail_outbox_model->send_pending();
        } catch (RuntimeException $exception) {
            (new Api_response())->error('mail_not_configured', $exception->getMessage(), 503);
        }
        (new Api_response())->success($result);
    }

    private function require_cli()
    {
        if (!defined('IS_CLI') || IS_CLI !== true) {
            http_response_code(404);
            exit('Not found.');
        }
    }

    private function require_database_configuration()
    {
        if (
            (getenv('DB_HOST') ?: '') === '' ||
            (getenv('DB_USERNAME') ?: '') === '' ||
            (getenv('DB_NAME') ?: '') === ''
        ) {
            fwrite(STDERR, "Configure DB_HOST, DB_USERNAME, and DB_NAME in the backend .env first.\n");
            exit(1);
        }
    }
}
