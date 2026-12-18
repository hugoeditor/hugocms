<?php
/*
 * HugoCMS Pro — dieser Bestandteil steht NICHT unter der AGPL.
 * Nutzung nur mit gültigem Pro-Schlüssel gemäß LICENSE-PRO im Wurzelverzeichnis.
 * SPDX-License-Identifier: LicenseRef-HugoCMS-Pro
 */

declare(strict_types=1);

namespace HugoCMS\FileManager\Pro\Questions;

use HugoCMS\FileManager\Exception\ApiException;

/**
 * Eingang der Rubrik „Fragen & Antworten“: Beiträge von Besuchern der
 * Webseite, die noch niemand geprüft hat.
 *
 * Ein Beitrag liegt hier, bis ihn ein angemeldeter Benutzer freigibt oder
 * verwirft — NICHT im Content-Baum. So gelangt ungeprüfter Text (auch Spam)
 * weder in den Hugo-Bau noch in das Git-Arbeitsverzeichnis der Webseite, und
 * die E-Mail-Adresse des Besuchers steht nie in einer Datei der Webseite: Sie
 * verschwindet mit dem Eintrag, sobald über ihn entschieden ist.
 *
 * Wie {@see \HugoCMS\FileManager\Review\ReviewStore}: JSON, eine Datei je
 * Eintrag, atomar über Tempdatei + rename, keine Datenbank. Daneben liegen das
 * Geheimnis für die Zeitmarke des Formulars und die Liste der letzten Eingänge
 * für die Mengenbegrenzung.
 */
final class QuestionStore
{
    /** Erlaubtes Format einer Eintragskennung. */
    private const string ID_PATTERN = '/^[a-f0-9]{16}$/';

    public function __construct(
        private readonly string $storageDir,
    ) {
    }

    /**
     * Offene Beiträge, älteste zuerst — in dieser Reihenfolge werden sie
     * sinnvollerweise beantwortet.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $out = [];
        foreach ($this->files() as $path) {
            $entry = $this->read($path);
            if ($entry !== null) {
                $out[] = $entry;
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) ($a['createdAt'] ?? ''), (string) ($b['createdAt'] ?? '')));

        return $out;
    }

    /** Anzahl offener Beiträge (ohne sie zu lesen). */
    public function count(): int
    {
        return count($this->files());
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $entry = $this->read($this->pathFor($id));
        if ($entry === null) {
            throw ApiException::notFound('QUESTION-NOT-FOUND');
        }

        return $entry;
    }

    /**
     * Legt einen neuen Beitrag ab und liefert seine Kennung.
     *
     * @param array<string, mixed> $entry
     */
    public function add(array $entry): string
    {
        $this->ensureDir($this->storageDir . '/pending');
        $id = bin2hex(random_bytes(8));
        $entry['id'] = $id;
        $this->writeAtomic($this->pathFor($id), (string) json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        return $id;
    }

    /** Entfernt einen Beitrag. Fehlender Beitrag ist kein Fehler. */
    public function delete(string $id): void
    {
        $path = $this->pathFor($id);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Geheimnis dieser Webseite für die signierte Zeitmarke und die
     * Absenderkennung; entsteht beim ersten Zugriff.
     */
    public function secret(): string
    {
        $file = $this->storageDir . '/secret';
        $value = @file_get_contents($file);
        if (is_string($value) && strlen($value) >= 32) {
            return $value;
        }
        $this->ensureDir($this->storageDir);
        $value = bin2hex(random_bytes(32));
        $this->writeAtomic($file, $value);
        @chmod($file, 0600);

        return $value;
    }

    /**
     * Mengenbegrenzung: Vermerkt den Eingang von $sender — oder lehnt ab, wenn
     * dieser Absender oder alle zusammen ihr Kontingent ausgeschöpft haben.
     * Prüfen und Vermerken geschehen unter EINER Sperre, sonst kämen
     * gleichzeitige Anfragen gemeinsam durch.
     *
     * Gespeichert wird nur die verschlüsselte Absenderkennung, nicht die
     * Adresse. Einträge, die älter als 24 Stunden sind, fallen heraus.
     *
     * @return ?string null = angenommen und vermerkt; sonst 'sender' oder 'total'
     */
    public function admit(string $sender, int $perSenderShort, int $perSenderDay, int $totalDay): ?string
    {
        $this->ensureDir($this->storageDir);
        $fp = @fopen($this->storageDir . '/intake.json', 'c+');
        if ($fp === false) {
            throw new ApiException('EIO', 500, 'QUESTION-STORAGE-FAILED');
        }
        try {
            flock($fp, LOCK_EX);
            $now = time();
            $list = json_decode((string) stream_get_contents($fp), true);
            $list = array_values(array_filter(
                is_array($list) ? $list : [],
                static fn (mixed $e): bool => is_array($e) && isset($e[0], $e[1]) && (int) $e[0] > $now - 86400,
            ));
            $short = 0;
            $day = 0;
            foreach ($list as [$time, $who]) {
                if ($who === $sender) {
                    $day++;
                    if ((int) $time > $now - 600) {
                        $short++;
                    }
                }
            }
            if ($short >= $perSenderShort || $day >= $perSenderDay) {
                return 'sender';
            }
            if (count($list) >= $totalDay) {
                return 'total';
            }
            $list[] = [$now, $sender];
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) json_encode($list));

            return null;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    // --- Speicher -----------------------------------------------------------

    /** @return list<string> */
    private function files(): array
    {
        $dir = $this->storageDir . '/pending';
        if (!is_dir($dir)) {
            return [];
        }

        return array_values(glob($dir . '/*.json') ?: []);
    }

    private function pathFor(string $id): string
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw ApiException::notFound('QUESTION-NOT-FOUND');
        }

        return $this->storageDir . '/pending/' . $id . '.json';
    }

    /** @return array<string, mixed>|null */
    private function read(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new ApiException('EIO', 500, 'QUESTION-STORAGE-FAILED');
        }
    }

    /** Atomar: erst in eine Tempdatei im selben Verzeichnis, dann umbenennen. */
    private function writeAtomic(string $path, string $content): void
    {
        $tmp = @tempnam(dirname($path), '.qst');
        if ($tmp === false || @file_put_contents($tmp, $content, LOCK_EX) === false || !@rename($tmp, $path)) {
            if (is_string($tmp)) {
                @unlink($tmp);
            }
            throw new ApiException('EIO', 500, 'QUESTION-STORAGE-FAILED');
        }
    }
}
