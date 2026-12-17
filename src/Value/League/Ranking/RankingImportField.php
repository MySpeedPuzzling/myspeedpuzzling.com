<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League\Ranking;

/**
 * What a column of an organiser's list of points may hold, and the headings it is recognised by (folded: no accents, lower
 * case). The organiser corrects the guess on the preview.
 */
enum RankingImportField: string
{
    case Name = 'name';
    case Event = 'event';
    case Day = 'day';
    case Points = 'points';
    case Place = 'place';
    case FieldSize = 'field';
    case Events = 'events';
    case Country = 'country';
    case Code = 'code';
    case Note = 'note';

    public function isRequired(): bool
    {
        return match ($this) {
            self::Name, self::Event, self::Day, self::Points => true,
            default => false,
        };
    }

    /**
     * @return non-empty-list<string>
     */
    public function headings(): array
    {
        return match ($this) {
            self::Name => ['name', 'full name', 'player', 'puzzler', 'competitor', 'participant', 'jmeno', 'jmeno a prijmeni', 'hrac', 'ucastnik', 'nombre', 'jugador', 'participante', 'nom', 'joueur', 'joueuse', 'spieler', 'teilnehmer', '名前', '氏名'],
            self::Event => ['event', 'event name', 'competition', 'tournament', 'contest', 'udalost', 'akce', 'soutez', 'zavod', 'evento', 'competicion', 'torneo', 'evenement', 'competition name', 'concours', 'veranstaltung', 'wettbewerb', 'turnier', '大会', 'イベント'],
            self::Day => ['day', 'date', 'event date', 'when', 'datum', 'kdy', 'den', 'fecha', 'dia', 'cuando', 'jour', 'tag', '日付', '日'],
            self::Points => ['points', 'pts', 'score', 'ranking points', 'body', 'pocet bodu', 'puntos', 'punkte', 'punktzahl', 'ポイント', '点数'],
            self::Place => ['place', 'rank', 'position', 'placement', 'finish', 'misto', 'umisteni', 'poradi', 'puesto', 'posicion', 'rang', 'platz', '順位'],
            self::FieldSize => ['field', 'field size', 'entrants', 'participants', 'competitors', 'number of participants', 'out of', 'pocet ucastniku', 'ucastniku', 'participantes', 'numero de participantes', 'nombre de participants', 'teilnehmerzahl', 'anzahl teilnehmer', '参加者数', '参加人数'],
            self::Events => ['events', 'number of events', 'counts as', 'counts as events', 'pocet akci', 'pocet udalosti', 'eventos', 'evenements', 'veranstaltungen', 'anzahl veranstaltungen', '大会数'],
            self::Country => ['country', 'country code', 'nationality', 'zeme', 'stat', 'pais', 'pays', 'land', '国'],
            self::Code => ['myspeedpuzzling code', 'myspeedpuzzling', 'msp code', 'msp id', 'myspeedpuzzling id', 'msp', 'player code', 'code', 'kod', 'codigo', 'spielercode', 'コード'],
            self::Note => ['note', 'notes', 'comment', 'remark', 'remarks', 'comments', 'poznamka', 'poznamky', 'nota', 'comentario', 'remarque', 'remarques', 'notiz', 'bemerkung', 'bemerkungen', 'メモ', '備考'],
        };
    }
}
