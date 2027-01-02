<?php
declare(strict_types=1);

namespace App\Command;

use App\Lib\Location;
use App\Lib\Storage\FileExistsException;
use App\Lib\Storage\FileTransfer;
use App\Lib\Storage\PathNotFoundException;
use App\Lib\Storage\S3Storage;
use App\Lib\Storage\StorageInterface;
use App\Lib\Storage\StorageItem;
use App\Lib\Storage\StorageProvider;
use App\Lib\StorageException;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Core\Configure;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Throwable;
use ZipArchive;

/**
 * Try every storage operation on the server of one company. Everything happens in one new folder with a random name.
 * The database and existing files stay unchanged.
 */
class CheckStorageCommand extends Command
{
    /**
     * Spaces, percent signs, hashes and accents show whether the server and the proxy keep names unchanged.
     */
    private const string NAME = 'Načrt 100% #1 & č.pdf';

    private const string WORD = 'Dopis.docx';

    private string $base = '';

    private string $staging = '';

    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'cde check_storage';
    }

    /**
     * @inheritDoc
     */
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription('Preveri vse operacije shrambe v začasni mapi na strežniku podjetja.')
            ->addArgument('company', ['required' => true, 'help' => 'UUID podjetja iz seznama podjetij'])
            ->addArgument('folder', ['required' => true, 'help' => 'Obstoječa mapa za preizkus, na primer /Test'])
            ->addOption('size', [
                'default' => '1',
                'help' => 'Velikost testne datoteke v MiB, največ Cde.maxUploadBytes',
            ]);
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $company = (string)$args->getArgument('company');
        $folder = rtrim((string)$args->getArgument('folder'), '/');
        $size = (string)$args->getOption('size');
        if (!str_starts_with($folder, '/') || !Location::validPath(substr($folder, 1))) {
            $io->error('Navedite celotno pot do obstoječe mape, na primer /Test.');

            return static::CODE_ERROR;
        }
        if (!preg_match('/^[1-9][0-9]{0,3}$/D', $size)) {
            $io->error('Velikost naj bo celo število od 1 do 9999.');

            return static::CODE_ERROR;
        }
        $bytes = min((int)$size * 1024 * 1024, (int)Configure::read('Cde.maxUploadBytes'));
        $this->base = $folder . '/_CDE_CHECK_' . bin2hex(random_bytes(8));
        $this->staging = $this->base . '/_CDE_STORAGE/_STAGING/' . bin2hex(random_bytes(16));
        try {
            return StorageProvider::run($company, function (StorageInterface $fs) use ($io, $folder, $bytes): int {
                $io->out('Začasna mapa: ' . $this->base);
                $ok = $this->steps($io, $this->reading($fs, $folder));
                if ($ok) {
                    $ok = $this->steps($io, $this->writing($fs, $bytes));
                    // Clean up after a failed step too, but keep the result of the check.
                    $ok = $this->steps($io, $this->cleaning($fs, $folder)) && $ok;
                }

                return $ok ? static::CODE_SUCCESS : static::CODE_ERROR;
            });
        } catch (StorageException $e) {
            $io->out('<error>FAIL</error> Povezava: ' . $e->getMessage());

            return static::CODE_ERROR;
        }
    }

    /**
     * Stop at the first failure, because later steps need the results of earlier ones.
     *
     * @param array<string, callable(): void> $steps
     */
    private function steps(ConsoleIo $io, array $steps): bool
    {
        foreach ($steps as $label => $step) {
            try {
                $step();
            } catch (Throwable $e) {
                // Provider and HTTP client messages hold no password. Others are not meant for display.
                $safe = $e instanceof StorageException || $e instanceof ExceptionInterface;
                $io->out('<error>FAIL</error> ' . $label . ': ' . ($safe ? $e->getMessage() : $e::class));

                return false;
            }
            $io->out('<success>OK</success>   ' . $label);
        }

        return true;
    }

    /**
     * @return array<string, callable(): void>
     */
    private function reading(StorageInterface $fs, string $folder): array
    {
        return [
            'Povezava in branje mape' => function () use ($fs, $folder): void {
                iterator_to_array($fs->listing($folder), false);
            },
            'Prepoznavanje manjkajoče mape' => function () use ($fs): void {
                $this->refused(
                    PathNotFoundException::class,
                    fn() => iterator_to_array($fs->listing($this->base), false),
                    'Strežnik je vrnil vsebino mape, ki ne obstaja.',
                );
            },
        ];
    }

    /**
     * @return array<string, callable(): void>
     */
    private function writing(StorageInterface $fs, int $bytes): array
    {
        $work = $this->base . '/Mapa 100%';
        $moved = $this->base . '/Premik/Nova mapa';
        $path = $work . '/' . self::NAME;
        $target = $moved . '/' . self::NAME;

        $steps = [
            'Ustvarjanje map' => function () use ($fs, $work): void {
                $fs->createFolder(dirname($this->base), basename($this->base));
                if ($fs instanceof S3Storage) {
                    $fs->checkConditions($this->base);
                }
                $fs->createFolders([$work]);
                // Setup repeats this for existing projects.
                $fs->createFolders([$work]);
            },
            sprintf('Nalaganje in prenos (%s)', $this->size($bytes)) => function () use ($fs, $work, $bytes): void {
                $this->upload($fs, $work, $bytes);
            },
            'Ime in velikost v seznamu' => function () use ($fs, $work, $bytes): void {
                $item = $this->find($fs, $work, self::NAME);
                $this->expect($item && !$item->isFolder && $item->size === $bytes, 'Ime ali velikost se ne ujema.');
            },
            'Nalaganje ne prepiše datoteke' => function () use ($fs, $work, $path): void {
                $before = $fs->metadata($path);
                $this->refused(
                    FileExistsException::class,
                    fn() => $this->upload($fs, $work, 10),
                    'Strežnik je prepisal obstoječo datoteko.',
                );
                $this->expect($fs->metadata($path) === $before, 'Obstoječa datoteka se je spremenila.');
            },
            'Izrecna zamenjava datoteke' => function () use ($fs, $work): void {
                $this->upload($fs, $work, 20, true);
            },
            'Zavrnitev spremenjene datoteke' => function () use ($fs, $path): void {
                [$size, $mtime] = $fs->metadata($path);
                $this->refused(
                    StorageException::class,
                    fn() => $fs->download($path, $size, $mtime + 1),
                    'Prenos ni opazil spremembe datoteke.',
                );
            },
            'Premik v novo mapo' => function () use ($fs, $work, $moved, $path, $target): void {
                $before = $this->hash($fs, $path);
                $fs->moveFile($path, $moved, ...$fs->metadata($path));
                $this->expect($this->hash($fs, $target) === $before, 'Vsebina premaknjene datoteke se ne ujema.');
                $this->expect($this->find($fs, $work, self::NAME) === null, 'Datoteka je ostala na starem mestu.');
            },
            'Premik ne prepiše datoteke' => function () use ($fs, $work, $moved, $path, $target): void {
                $before = $this->hash($fs, $target);
                $this->upload($fs, $work, 30);
                $this->refused(
                    FileExistsException::class,
                    fn() => $fs->moveFile($path, $moved, ...$fs->metadata($path)),
                    'Strežnik je prepisal datoteko na cilju.',
                );
                $this->expect($fs->metadata($path)[0] === 30, 'Izvorna datoteka se je spremenila.');
                $this->expect($this->hash($fs, $target) === $before, 'Datoteka na cilju se je spremenila.');
            },
            'Premik pripravljene revizije' => function () use ($fs): void {
                // A submission moves its verified copy inside protected storage, where S3 copies on the server.
                $copy = $this->base . '/_CDE_STORAGE/Revizija/' . self::NAME;
                $fs->createFolders([dirname($this->staging, 2), dirname($this->staging), $this->staging]);
                $this->upload($fs, $this->staging, 40);
                $path = $this->staging . '/' . self::NAME;
                $before = $this->hash($fs, $path);
                $fs->moveFile($path, dirname($copy), ...$fs->metadata($path));
                $this->expect($this->hash($fs, $copy) === $before, 'Vsebina premaknjene revizije se ne ujema.');
                $this->expect($this->find($fs, $this->staging, self::NAME) === null, 'Pripravljena kopija je ostala.');
                $fs->discardStaged($path);
            },
            'Mapa z vsebino ostane' => function () use ($fs, $work, $path): void {
                $fs->removeEmptyFolder($work);
                $this->expect($fs->metadata($path)[0] === 30, 'Vsebina mape se je spremenila.');
            },
        ];
        if (in_array('docx', (array)Configure::read('Cde.extensions'), true)) {
            // SharePoint can write library columns into Office files. Revisions of such files would fail verification.
            $steps['Dokument Word ostane nespremenjen'] = function () use ($fs, $work): void {
                $stream = $this->word();
                try {
                    $this->send($fs, $work, self::WORD, $stream, (int)fstat($stream)['size']);
                } finally {
                    fclose($stream);
                }
            };
        }

        return $steps;
    }

    /**
     * Discard only the files of this check. A folder with anything else stays and is reported.
     *
     * @return array<string, callable(): void>
     */
    private function cleaning(StorageInterface $fs, string $folder): array
    {
        return [
            'Čiščenje začasne mape' => function () use ($fs, $folder): void {
                $storage = $this->base . '/_CDE_STORAGE';
                $folders = [
                    $this->base . '/Mapa 100%', $this->base . '/Premik/Nova mapa', $storage . '/Revizija',
                ];
                try {
                    try {
                        $fs->discardStaged($this->staging . '/' . self::NAME);
                    } catch (PathNotFoundException) {
                        // The check of the revision did not start or has already removed this folder.
                    }
                    foreach ($folders as $source) {
                        // Files can be discarded only in the staging area, the same as in a project.
                        $staging = $storage . '/_STAGING/' . bin2hex(random_bytes(16));
                        foreach ([self::NAME, self::WORD] as $name) {
                            try {
                                $found = $this->find($fs, $source, $name);
                            } catch (PathNotFoundException) {
                                break;
                            }
                            if ($found) {
                                $path = $source . '/' . $name;
                                $fs->moveFile($path, $staging, ...$fs->metadata($path));
                                $fs->discardStaged($staging . '/' . $name);
                            }
                        }
                    }
                    $parents = [$this->base . '/Premik', $storage . '/_STAGING', $storage, $this->base];
                    foreach ([...$folders, ...$parents] as $path) {
                        $fs->removeEmptyFolder($path);
                    }
                    $left = $this->find($fs, $folder, basename($this->base)) !== null;
                } catch (StorageException | ExceptionInterface $e) {
                    throw new StorageException($e->getMessage() . ' Ročno odstranite ' . $this->base . '.', 0, $e);
                }
                $this->expect(!$left, 'Ročno odstranite ' . $this->base . '.');
            },
        ];
    }

    /**
     * Upload random content.
     */
    private function upload(StorageInterface $fs, string $folder, int $bytes, bool $replace = false): void
    {
        $stream = tmpfile();
        if (!$stream) {
            throw new StorageException('Začasne datoteke ni mogoče ustvariti.');
        }
        try {
            for ($left = $bytes; $left > 0; $left -= $length) {
                $length = min($left, 1024 * 1024);
                $this->expect(
                    fwrite($stream, random_bytes($length)) === $length,
                    'Na lokalnem disku ni dovolj prostora za testno datoteko.',
                );
            }
            rewind($stream);
            $this->send($fs, $folder, self::NAME, $stream, $bytes, $replace);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Upload a stream and compare it with the copy on the server.
     *
     * @param resource $stream
     */
    private function send(
        StorageInterface $fs,
        string $folder,
        string $name,
        $stream,
        int $bytes,
        bool $replace = false,
    ): void {
        $hash = FileTransfer::checksum($stream, $bytes);
        $fs->uploadStream($folder, $name, $stream, false, $replace);
        $this->expect(
            $this->hash($fs, $folder . '/' . $name) === $hash,
            'Vsebina na strežniku se ne ujema z naloženo.',
        );
    }

    /**
     * Build the smallest valid Word document.
     *
     * @return resource
     */
    private function word()
    {
        $path = (string)tempnam(TMP, 'cde');
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $office = 'http://schemas.openxmlformats.org/';
        $main = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', $xml . '<Types xmlns="' . $office . 'package/2006/content-types">' .
            '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>' .
            '<Override PartName="/word/document.xml" ContentType="' . $main . '"/></Types>');
        $zip->addFromString('_rels/.rels', $xml . '<Relationships xmlns="' . $office . 'package/2006/relationships">' .
            '<Relationship Id="rId1" Target="word/document.xml" Type="' . $office .
            'officeDocument/2006/relationships/officeDocument"/></Relationships>');
        $zip->addFromString('word/document.xml', $xml . '<w:document xmlns:w="' . $office .
            'wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>BIMoblak</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $stream = fopen('php://temp', 'w+b');
        $content = (string)file_get_contents($path);
        unlink($path);
        if (!$stream || $content === '') {
            throw new StorageException('Testnega dokumenta ni mogoče ustvariti.');
        }
        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }

    /**
     * Download the current version and return its checksum.
     */
    private function hash(StorageInterface $fs, string $path): string
    {
        [$size, $mtime] = $fs->metadata($path);
        $stream = $fs->download($path, $size, $mtime);
        try {
            return FileTransfer::checksum($stream, $size);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Find one entry by its exact name.
     */
    private function find(StorageInterface $fs, string $folder, string $name): ?StorageItem
    {
        return array_find(
            iterator_to_array($fs->listing($folder), false),
            fn(StorageItem $item): bool => $item->name === $name,
        );
    }

    /**
     * An operation that must fail with the given exception. Any other failure is reported as it is.
     *
     * @param class-string<\App\Lib\StorageException> $exception
     */
    private function refused(string $exception, callable $operation, string $message): void
    {
        try {
            $operation();
        } catch (StorageException $e) {
            if ($e instanceof $exception) {
                return;
            }

            throw $e;
        }

        throw new StorageException($message);
    }

    /**
     * Stop the step with a readable reason.
     */
    private function expect(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new StorageException($message);
        }
    }

    /**
     * Show the actual size, because the upload limit can be lower than the requested size.
     */
    private function size(int $bytes): string
    {
        return $bytes < 1024 * 1024 ? $bytes . ' B' : intdiv($bytes, 1024 * 1024) . ' MiB';
    }
}
