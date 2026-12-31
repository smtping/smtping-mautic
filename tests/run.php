<?php

// The bundle on the real Guzzle, Symfony console and Doctrine DBAL that Mautic ships, against the fake API. Only Mautic's own
// classes are replaced.

namespace Mautic\LeadBundle\Entity {
    class LeadField { public array $set = []; public function __call($n, $a) { $this->set[$n] = $a[0]; return $this; } }
}
namespace Mautic\LeadBundle\Model {
    class FieldModel
    {
        public array $fields = [];
        public function __construct(private \Doctrine\DBAL\Connection $c) {}
        public function getEntityByAlias($a) { return $this->fields[$a] ?? null; }
        public function saveEntity($f) { $a = $f->set['setAlias']; $this->fields[$a] = $f; $this->c->executeStatement("ALTER TABLE leads ADD COLUMN $a VARCHAR(255)"); }
    }
}
namespace Mautic\IntegrationsBundle\Exception { class IntegrationNotFoundException extends \Exception {} }
namespace Mautic\PluginBundle\Entity {
    class Integration
    {
        public function __construct(private string $key, private string $bands) {}
        public function getIsPublished() { return true; }
        public function getApiKeys() { return ['apiKey' => $this->key]; }
        public function getFeatureSettings() { return ['integration' => ['block_bands' => $this->bands]]; }
        public function getIntegrationConfiguration() { return $this; }
    }
}
namespace Mautic\IntegrationsBundle\Helper {
    class IntegrationsHelper
    {
        public function __construct(private \Mautic\PluginBundle\Entity\Integration $i) {}
        public function getIntegration($n) { return $this->i; }
    }
}
namespace MauticPlugin\SmtpingBundle\Integration { class SmtpingIntegration { public const NAME = 'Smtping'; } }
namespace Mautic\FormBundle { final class FormEvents { public const FORM_ON_BUILD = 'mautic.form_on_build'; } }
namespace Mautic\FormBundle\Event {
    class FormBuilderEvent {}
    class ValidationEvent
    {
        public ?string $failed = null;
        public function __construct(private string $v) {}
        public function getValue() { return $this->v; }
        public function failedValidation($m) { $this->failed = $m; }
    }
}
namespace Mautic\CampaignBundle { final class CampaignEvents { public const CAMPAIGN_ON_BUILD = 'mautic.campaign_on_build'; } }
namespace Mautic\CampaignBundle\Event {
    class CampaignBuilderEvent {}
    class PendingEvent {}
    class ConditionEvent
    {
        public ?bool $passed = null;
        public function __construct(private int $contact, private array $bands) {}
        public function checkContext($c) { return true; }
        public function getEventConfig() { return $this; }
        public function getProperties() { return ['bands' => $this->bands]; }
        public function getLog() { return $this; }
        public function getLead() { return $this; }
        public function getId() { return $this->contact; }
        public function pass() { $this->passed = true; }
        public function fail() { $this->passed = false; }
    }
}

namespace {
    use Mautic\CampaignBundle\Event\ConditionEvent;
    use Mautic\FormBundle\Event\ValidationEvent;
    use MauticPlugin\SmtpingBundle\Command\VerifyContactsCommand;
    use MauticPlugin\SmtpingBundle\EventListener\CampaignSubscriber;
    use MauticPlugin\SmtpingBundle\EventListener\FormSubscriber;
    use MauticPlugin\SmtpingBundle\Service\ContactFields;
    use MauticPlugin\SmtpingBundle\Service\Settings;
    use Symfony\Component\Console\Tester\CommandTester;

    error_reporting(E_ALL & ~E_DEPRECATED);
    require __DIR__.'/helpers.php';
    require __DIR__.'/vendor/autoload.php';
    $plugin = plugin_copy(dirname(__DIR__), getenv('API'));
    spl_autoload_register(function ($c) use ($plugin) {
        $p = 'MauticPlugin\\SmtpingBundle\\';
        if (str_starts_with($c, $p) && is_file($f = $plugin.'/'.str_replace('\\', '/', substr($c, strlen($p))).'.php')) {
            require $f;
        }
    });

    function setup(string $key, string $bands, array $emails): array
    {
        $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE leads (id INTEGER PRIMARY KEY, email VARCHAR(255))');
        foreach ($emails as $e) {
            $db->insert('leads', ['email' => $e]);
        }
        $settings = new Settings(new Mautic\IntegrationsBundle\Helper\IntegrationsHelper(new Mautic\PluginBundle\Entity\Integration($key, $bands)));

        return [$db, $settings, new ContactFields(new Mautic\LeadBundle\Model\FieldModel($db), $db)];
    }
    function verify(Settings $s, ContactFields $f): array
    {
        $t = new CommandTester(new VerifyContactsCommand($s, $f));

        return [$t->execute([]), $t->getDisplay()];
    }
    function form(Settings $s, string $email): ?string
    {
        $e = new ValidationEvent($email);
        (new FormSubscriber($s, new Psr\Log\NullLogger()))->onFormValidate($e);

        return $e->failed;
    }
    function condition(Settings $s, ContactFields $f, int $contact, string $band): ?bool
    {
        $e = new ConditionEvent($contact, [$band]);
        (new CampaignSubscriber($s, $f))->onCondition($e);

        return $e->passed;
    }
    $more = array_map(fn ($i) => "more$i@corp.example", range(1, 8)); // above 10 contacts: a bulk job
    $refused = 'This email address cannot be used. Please enter another one.';

    // Today's API, bulk
    [$db, $s, $f] = setup('new', 'avoid', array_merge(['risky@corp.example', 'ok@catchall.example', 'gone@catchall.example', 'any@catchall.example', 'later@corp.example'], $more));
    [$code, $out] = verify($s, $f);
    check('the bulk command succeeds', 0, $code);
    check('it counts each band', true, str_contains($out, 'Done. safe: 1, judgement: 3, avoid: 1'));
    check('it says how many catch-alls were resolved', true, str_contains($out, 'Catch-all resolved: 1 valid, 1 invalid (already included in the counts below).'));
    check('a risky contact is stored', ['risky', 'judgement'], array_values($db->fetchAssociative('SELECT smtping_status, smtping_band FROM leads WHERE id = 1')));
    check('an unknown verdict is stored in its band', ['a_future_verdict', 'judgement'], array_values($db->fetchAssociative('SELECT smtping_status, smtping_band FROM leads WHERE id = 5')));
    check('a campaign routes the risky contact to judgement', true, condition($s, $f, 1, 'judgement'));
    check('... not to avoid', false, condition($s, $f, 1, 'avoid'));

    // Today's API, one by one, and forms
    [$db, $s, $f] = setup('new', 'avoid', ['risky@corp.example', 'gone@catchall.example']);
    [$code, $out] = verify($s, $f);
    check('a short list is verified one by one', [0, true], [$code, str_contains($out, 'Done. safe: 0, judgement: 1, avoid: 1')]);
    check('a form accepts a risky address', null, form($s, 'risky@corp.example'));
    check('a form accepts a resolved valid', null, form($s, 'ok@catchall.example'));
    check('a form refuses an invalid one', $refused, form($s, 'gone@catchall.example'));
    [, $s] = setup('new', 'avoid_judgement', []);
    check('risky is refused only when judgement is blocked', $refused, form($s, 'risky@corp.example'));

    // An older answer
    [$db, $s, $f] = setup('old', 'avoid', array_merge(['info@catchall.example', 'ok@corp.example', 'gone@corp.example', 'who@corp.example'], $more));
    [$code, $out] = verify($s, $f);
    check('an older list is read, valid_catchall without a band stays safe', [0, true], [$code, str_contains($out, 'Done. safe: 2, judgement: 1, avoid: 1')]);
    check('it says nothing about resolved catch-alls', false, str_contains($out, 'Catch-all resolved'));
    check('a form accepts the retired verdict', null, form($s, 'info@catchall.example'));

    // How many times the API receives a request it answers with this code.
    function received(int $code, callable $call): int
    {
        @unlink(sys_get_temp_dir().'/smtping-received');
        try {
            $call('fail-'.$code);
        } catch (Exception $e) {
        }

        return strlen((string) @file_get_contents(sys_get_temp_dir().'/smtping-received'));
    }
    check('a list is created once after 500', 1, received(500, fn ($k) => (new MauticPlugin\SmtpingBundle\Api\SmtpingClient($k))->createBulk(['ann@example.com'])));
    check('a list is created once after 502', 1, received(502, fn ($k) => (new MauticPlugin\SmtpingBundle\Api\SmtpingClient($k))->createBulk(['ann@example.com'])));
    check('a list is created once after 504', 1, received(504, fn ($k) => (new MauticPlugin\SmtpingBundle\Api\SmtpingClient($k))->createBulk(['ann@example.com'])));
    check('it is sent again after 503: nothing was done', 4, received(503, fn ($k) => (new MauticPlugin\SmtpingBundle\Api\SmtpingClient($k))->createBulk(['ann@example.com'])));
    check('a read is sent again', 4, received(500, fn ($k) => (new MauticPlugin\SmtpingBundle\Api\SmtpingClient($k))->getBulk('job-1')));
    echo "All good\n";
}
