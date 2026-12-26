<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\Messenger;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\TransportInterface;

final readonly class FileTransport implements TransportInterface
{
    public function __construct(private string $directory)
    {
    }

    public function get(): iterable
    {
        if (!is_dir($this->directory)) {
            throw new TransportException(sprintf('The queue directory "%s" does not exist.', $this->directory));
        }

        foreach (glob($this->directory . '/*.message') ?: [] as $file) {
            $claimed = $file . '.claimed';
            if (@rename($file, $claimed)) {
                $envelope = (new PhpSerializer())->decode(['body' => (string) file_get_contents($claimed)]);

                return [$envelope->with(new TransportMessageIdStamp($claimed))];
            }
        }

        return [];
    }

    public function ack(Envelope $envelope): void
    {
        $this->remove($envelope);
    }

    public function reject(Envelope $envelope): void
    {
        $this->remove($envelope);
    }

    public function send(Envelope $envelope): Envelope
    {
        $encoded = (new PhpSerializer())->encode($envelope->withoutAll(TransportMessageIdStamp::class));
        $file = sprintf('%s/%.6F-%s', $this->directory, microtime(true), bin2hex(random_bytes(4)));
        file_put_contents($file . '.tmp', $encoded['body']);
        rename($file . '.tmp', $file . '.message');

        return $envelope;
    }

    private function remove(Envelope $envelope): void
    {
        $id = $envelope->last(TransportMessageIdStamp::class)?->getId();
        if (\is_string($id)) {
            @unlink($id);
        }
    }
}
