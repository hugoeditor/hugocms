<?php

declare(strict_types=1);

namespace HugoCMS\FileManager;

/**
 * Die von HugoCMS unterstützten Claude-Modelle — die EINE Stelle im Backend,
 * an der sie stehen. Alles andere (Konfiguration, Modell-Auswahl, Abruf der
 * Liste bei der API, Sitzungs-Übersteuerung im Assistenten) fragt hier nach.
 *
 * Bewusst eine geschlossene Liste statt „jede gültige Modell-ID": Die
 * Anfragen des Assistenten und der Content-Qualitätsprüfung sind auf genau
 * diese Generation zugeschnitten (adaptives Thinking ist immer an, ein
 * erzwungenes Werkzeug gibt es nicht mehr, der Aufwand wird über
 * output_config.effort gesteuert). Ältere Modelle lehnen Teile davon ab,
 * deshalb werden sie nicht mehr angeboten und nicht mehr angenommen.
 *
 * Rückt eine Generation nach, sind SUPPORTED, DEFAULT und FAMILIES hier
 * anzupassen — und im Client die Rückfall-Liste in
 * frontend/src/util/aiModels.js.
 */
final class AiModels
{
    /** Standardmodell, wenn nichts oder etwas Unbrauchbares konfiguriert ist. */
    public const string DEFAULT = 'claude-opus-5-5';

    /**
     * Unterstützte Modelle in der Reihenfolge der Auswahlfelder.
     *
     * @var list<string>
     */
    public const array SUPPORTED = [
        'claude-opus-5-5',   // Standard des Assistenten
        'claude-fable-5-2',  // stärkstes Modell, doppelter Preis
        'claude-sonnet-5-5', // ausgewogen, günstiger als Opus
        'claude-haiku-5-5',  // schnell und sehr günstig
    ];

    /**
     * Modellreihe → unterstütztes Modell dieser Reihe. Darüber finden
     * Kennungen aus bestehenden Installationen (claude-opus-5,
     * claude-sonnet-5, claude-haiku-4-5 …) ihren Nachfolger.
     *
     * @var array<string, string>
     */
    private const array FAMILIES = [
        'fable' => 'claude-fable-5-2',
        'opus' => 'claude-opus-5-5',
        'sonnet' => 'claude-sonnet-5-5',
        'haiku' => 'claude-haiku-5-5',
    ];

    public static function isSupported(string $model): bool
    {
        return in_array($model, self::SUPPORTED, true);
    }

    /**
     * Bildet eine beliebige Modell-Kennung auf ein unterstütztes Modell ab:
     * unterstützte bleiben, ältere derselben Reihe werden zu deren aktuellem
     * Modell, alles andere (auch leer) zum Standard. So laufen bestehende
     * Installationen ohne Eingriff in die hugocms.ini weiter.
     */
    public static function resolve(string $model): string
    {
        $model = strtolower(trim($model));
        // Datums-Suffix der API (claude-haiku-5-5-20261001) zählt nicht.
        $model = (string) preg_replace('/-\d{8}$/', '', $model);
        if (self::isSupported($model)) {
            return $model;
        }
        foreach (self::FAMILIES as $family => $current) {
            if (str_contains($model, $family)) {
                return $current;
            }
        }

        return self::DEFAULT;
    }

    /**
     * Reduziert eine Liste auf die unterstützten Modelle, in der Reihenfolge
     * von SUPPORTED und ohne Doppelte. Kennungen mit Datums-Suffix zählen als
     * ihr Modell; ältere Modelle fallen weg (kein Abbilden auf Nachfolger —
     * eine Auswahlliste soll nur zeigen, was wirklich vorhanden ist).
     *
     * @param iterable<mixed> $models
     * @return list<string>
     */
    public static function filter(iterable $models): array
    {
        $present = [];
        foreach ($models as $model) {
            $id = strtolower(trim((string) $model));
            $present[(string) preg_replace('/-\d{8}$/', '', $id)] = true;
        }

        return array_values(array_filter(
            self::SUPPORTED,
            static fn (string $id): bool => isset($present[$id]),
        ));
    }
}
