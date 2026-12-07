<?php
// Spike (home collection F): write under private/ through the object_storage Flysystem on dev Garage, presign a GET.
// usage: php var/spike-private-storage.php write|delete <key>...
declare(strict_types=1);

use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStores;
use SpeedPuzzling\Web\Services\OnlineRounds\S3QueryPresigner;
use SpeedPuzzling\Web\Services\Storage\UploadSpool;
use SpeedPuzzling\Web\SymfonyApplicationKernel;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Dotenv\Dotenv;

require __DIR__ . '/../vendor/autoload.php';
(new Dotenv())->bootEnv(__DIR__ . '/../.env');

$kernel = new class('dev', false) extends SymfonyApplicationKernel {
    public function getCacheDir(): string
    {
        return $this->getProjectDir() . '/var/cache/spike';
    }

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                foreach ([Filesystem::class, S3QueryPresigner::class, OnlineMediaStores::class, UploadSpool::class] as $id) {
                    $container->hasAlias($id) ? $container->getAlias($id)->setPublic(true) : $container->findDefinition($id)->setPublic(true);
                }
            }
        });
    }
};
$kernel->boot();
$c = $kernel->getContainer();
$fs = $c->get(Filesystem::class);
$stores = $c->get(OnlineMediaStores::class);
$presigner = $c->get(S3QueryPresigner::class);
$spool = $c->get(UploadSpool::class);

[$_, $action] = $argv;
$keys = array_slice($argv, 2);

foreach ($keys as $key) {
    if ($action === 'write') {
        $img = new Imagick();
        $img->newImage(64, 48, new ImagickPixel('#3366cc'));
        $img->setImageFormat('jpeg');
        $bytes = $img->getImageBlob();
        $fs->write($key, $bytes);
        echo "written $key sha1=" . sha1($bytes) . ' bytes=' . strlen($bytes) . "\n";
        echo '  spooled (S3 write failed over)? ' . ($spool->hasPayload($key) ? 'YES' : 'no') . "\n";
        echo '  fileExists via Flysystem: ' . ($fs->fileExists($key) ? 'yes' : 'no') . "\n";
        try {
            echo '  visibility: ' . $fs->visibility($key) . "\n";
        } catch (Throwable $e) {
            echo '  visibility: n/a (' . $e::class . ")\n";
        }
        $public = $stores->publicLocation(OnlineMediaStore::Primary);
        echo '  bucket (public location) = ' . $public->bucket . ', S3_BUCKET = ' . $_SERVER['S3_BUCKET'] . ', endpoint = ' . $public->endpoint . "\n";
        echo 'URL ' . $presigner->presign($public, 'GET', $key, [], new DateTimeImmutable(), 900) . "\n";
    } else {
        $fs->delete($key);
        echo "deleted $key, exists: " . ($fs->fileExists($key) ? 'yes' : 'no') . "\n";
    }
}
