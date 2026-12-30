<?php

namespace App\Services\OnlineEntries;

use App\Models\Competition;
use Illuminate\Support\Str;
use stdClass;

/**
 * A pasted list or CSV, read into the items an Online entry is made of. It only works out which cell is what:
 * EntryContent then cleans and checks them as if they'd been typed, so there are no rules here about what an
 * entry can be. Nothing is saved.
 *
 * Each row is a competitor, or a team on a form without competitors. Rows with the same team go in it once, and
 * a row with no team goes in the one above.
 */
class EntryList
{
    /** In characters: longer than any list that fits in an entry */
    public const LONGEST = 200_000;

    private const MOST_COLUMNS = 50;

    /** Headings people use, beside a field's own name */
    private const ALSO_CALLED = [
        'name.club' => ['club', 'university'],
        'name.team' => ['team', 'squad'],
        // first and last names in two columns are put together
        'name.competitor' => ['name', 'competitor', 'swimmer', 'athlete', 'member', 'full name', 'first name', 'firstname', 'forename', 'last name', 'lastname', 'surname'],
        'leagues' => ['league', 'category'],
    ];

    /** @var array<string, array{label: string, kind: string, read: callable|null}> what a column can be, by id */
    private array $fields = [];

    /** @var array<int, string|null> the field each column is */
    private array $columns;

    /** @var array<int, array{row: int, message: string}> */
    private array $problems = [];

    /** @var array<string, int> the row each item, and each "item.field", came from */
    private array $rows = [];

    /** @var array<string, true> each "item.field" that already has a problem */
    private array $reported = [];

    public function __construct(private EntryContent $content, private Competition $comp)
    {
        foreach ($content->levels() as $level => $kind) {
            $this->fields["name.$kind"] = ['label' => ucfirst($kind) . ' name', 'kind' => $kind, 'read' => null];

            if ($content->takesLeagues($level)) {
                $this->fields['leagues'] = ['label' => 'Leagues', 'kind' => $kind, 'read' => $this->readLeagues(...)];
            }
        }

        foreach ($content->events() as $event) {
            $this->fields["seeds.{$event['id']}"] = ['label' => $event['name'], 'kind' => $event['kind'], 'read' => fn (string $cell) => $cell];
        }

        foreach ($content->questions()->whereIn('scope', $content->levels()) as $question) {
            $this->fields["answers.{$question->id}"] = [
                'label' => $question->label,
                'kind' => $question->scope,
                'read' => fn (string $cell) => $question->answerType()->fromText($question, $cell),
            ];
        }
    }

    /**
     * What the entry would be with the list in it, and what's wrong with any row.
     *
     * @param  bool|null  $header  whether the first row is headings. Null to work it out
     * @param  array<int, string|null>|null  $columns  the field each column is. Null to work it out
     * @param  array  $current  the entry's items now
     * @param  bool  $replace  the list takes the place of its teams and competitors, rather than joining them
     */
    public function read(string $text, ?bool $header, ?array $columns, array $current, bool $replace): array
    {
        $rows = $this->split($text);
        $first = reset($rows) ?: [];
        $header ??= array_filter(array_map($this->fieldCalled(...), $first)) !== [];
        $headings = $header ? $first : [];
        // keeps each row's number
        $rows = $header ? array_slice($rows, 1, null, true) : $rows;
        $count = min(self::MOST_COLUMNS, $first ? max(count($first), ...array_map('count', $rows), ...[0]) : 0);

        $columns ??= $this->guess($headings, $count);
        $this->columns = [];
        for ($i = 0; $i < $count; $i++) {
            $field = $columns[$i] ?? null;
            $this->columns[$i] = is_string($field) && isset($this->fields[$field]) ? $field : null;
        }

        $items = $this->content->clean($this->build($rows, $this->content->clean($current), $replace));
        $this->check($items);
        usort($this->problems, fn ($a, $b) => $a['row'] <=> $b['row']);

        $made = array_count_values(array_column(
            array_filter(EntryContent::flatten($items), fn ($item) => isset($this->rows[$item['id']])),
            'kind',
        ));

        return [
            'fields' => array_map(fn ($id) => ['id' => $id, 'label' => $this->fields[$id]['label']], array_keys($this->fields)),
            'header' => $header,
            'columns' => array_map(fn ($i) => [
                'heading' => $this->tidy($headings[$i] ?? ''),
                'sample' => $this->sample($rows, $i),
                'field' => $this->columns[$i],
            ], array_keys($this->columns)),
            'items' => $items,
            'made' => ['team' => $made['team'] ?? 0, 'competitor' => $made['competitor'] ?? 0],
            'problems' => $this->problems,
        ];
    }

    // Reading the text

    /** @return array<int, string[]> by row number, counting from 1 as a spreadsheet does. Empty rows are left out */
    private function split(string $text): array
    {
        $text = str_replace(["\u{FEFF}", "\r\n", "\r"], ['', "\n", "\n"], $text);
        $line = strtok($text, "\n") ?: '';

        // copied from a spreadsheet it's tabs. Saved from one it's commas, or semicolons in some countries
        $separator = match (true) {
            str_contains($line, "\t") => "\t",
            substr_count($line, ';') > substr_count($line, ',') => ';',
            default => ',',
        };

        $file = fopen('php://temp', 'r+');
        fwrite($file, $text);
        rewind($file);
        $rows = [];

        for ($number = 1; ($cells = fgetcsv($file, separator: $separator, escape: '')) !== false; $number++) {
            if (implode('', array_map($this->tidy(...), $cells)) !== '') {
                $rows[$number] = $cells;
            }
        }

        fclose($file);

        return $rows;
    }

    private function tidy(?string $cell): string
    {
        return Str::squish((string) $cell);
    }

    private function sample(array $rows, int $column): array
    {
        $sample = [];

        foreach ($rows as $cells) {
            if (count($sample) < 3 && ($cell = $this->tidy($cells[$column] ?? '')) !== '') {
                $sample[] = Str::limit($cell, 40);
            }
        }

        return $sample;
    }

    // Matching columns

    private function fieldCalled(?string $heading): ?string
    {
        $heading = mb_strtolower($this->tidy($heading));

        foreach ($this->fields as $id => $field) {
            if ($heading !== '' && ($heading === mb_strtolower($field['label']) || in_array($heading, self::ALSO_CALLED[$id] ?? [], true))) {
                return $id;
            }
        }

        return null;
    }

    /** @return array<int, string|null> */
    private function guess(array $headings, int $count): array
    {
        if ($headings) {
            return array_map($this->fieldCalled(...), $headings);
        }

        // with nothing to go on: the team, then who's in it
        return array_slice(array_values(array_intersect(['name.team', 'name.competitor'], array_keys($this->fields))), 0, $count);
    }

    // Building the items. A node is an item, the nodes in it, and those that were in it before the list, by name

    private function build(array $rows, array $current, bool $replace): array
    {
        $levels = $this->content->levels();
        $club = $levels[0] === 'club' ? $this->node($current[0] ?? $this->item('club')) : null;
        $top = $club ?? $this->node(['children' => $current]);
        $hasTeams = in_array('team', $levels);
        $hasCompetitors = in_array('competitor', $levels);

        $this->clear($top, $replace);
        $team = $hasTeams ? null : $top;
        $teams = [];

        foreach ($rows as $row => $cells) {
            if ($club) {
                $this->nameClub($club, $this->name('club', $cells), $row);
            }

            if ($hasTeams && ($name = $this->name('team', $cells)) !== '') {
                $key = mb_strtolower($name);
                // without competitors, each row is a team of its own
                $team = ($hasCompetitors ? $teams[$key] ?? null : null) ?? $this->take($top, 'team', $name, $row, $replace);
                $teams[$key] = $team;
            } elseif ($hasTeams && !$hasCompetitors) {
                $this->problem($row, 'There\'s no team name.');
                continue;
            }

            if (!$team) {
                $this->problem($row, "There's no team on this row, or above it.");
                continue;
            }

            if ($hasTeams) {
                $this->fill($team, 'team', $cells, $row);
            }

            if (!$hasCompetitors) {
                continue;
            }

            if (($name = $this->name('competitor', $cells)) !== '') {
                $this->fill($this->take($team, 'competitor', $name, $row, $replace), 'competitor', $cells, $row);
            } elseif (!$hasTeams || $this->hasCells('competitor', $cells)) {
                $this->problem($row, "There's no competitor name.");
            }
        }

        $items = $this->tree($top);

        return $club ? [$items] : $items['children'];
    }

    private function item(string $kind, ?string $id = null): array
    {
        return ['id' => $id ?? (string) Str::uuid(), 'kind' => $kind, 'name' => '', 'leagues' => [], 'seeds' => [], 'answers' => [], 'children' => []];
    }

    private function node(array $item): stdClass
    {
        $node = new stdClass();
        $node->children = array_map($this->node(...), $item['children'] ?? []);
        $node->before = [];
        foreach ($node->children as $child) {
            $node->before[mb_strtolower($child->item['name'])][] = $child;
        }
        $node->item = ['answers' => [], ...$item, 'children' => []];

        return $node;
    }

    private function tree(stdClass $node): array
    {
        return [...$node->item, 'children' => array_map($this->tree(...), $node->children)];
    }

    /** Leaves room for the list: takes out everything it replaces, or only what hasn't been filled in */
    private function clear(stdClass $node, bool $replace): void
    {
        foreach ($node->children as $child) {
            $this->clear($child, $replace);
        }

        $node->children = $replace ? [] : array_values(array_filter($node->children, fn ($child) => $child->children
            || $child->item['name'] !== '' || $child->item['leagues'] || $child->item['seeds'] || $child->item['answers']));
    }

    /** One that was there before with this name keeps its id, so an Organiser sees what changed, not everything as new */
    private function take(stdClass $parent, string $kind, string $name, int $row, bool $replace): stdClass
    {
        $key = mb_strtolower($name);
        $parent->before[$key] ??= [];
        $node = array_shift($parent->before[$key]);

        if (!$node || $replace) {
            $before = $node;
            $node = $this->node($this->item($kind, $before?->item['id']));
            $node->before = $before->before ?? [];
            $parent->children[] = $node;
        }

        $node->item['name'] = $name;
        $this->rows[$node->item['id']] = $row;

        return $node;
    }

    /** Every column that's this kind's name, put together */
    private function name(string $kind, array $cells): string
    {
        $parts = array_map(fn ($column) => $cells[$column] ?? '', array_keys($this->columns, "name.$kind", true));

        return $this->tidy(implode(' ', $parts));
    }

    private function nameClub(stdClass $club, string $name, int $row): void
    {
        if ($name === '') {
            return;
        }

        if (isset($this->rows['club']) && mb_strtolower($club->item['name']) !== mb_strtolower($name)) {
            $this->problem($row, "This form is for one club, so everyone is in {$club->item['name']}.");
            return;
        }

        $this->rows['club'] ??= $row;
        $club->item['name'] = $name;
    }

    private function hasCells(string $kind, array $cells): bool
    {
        foreach ($this->columns as $column => $field) {
            if ($field && $this->fields[$field]['kind'] === $kind && $this->tidy($cells[$column] ?? '') !== '') {
                return true;
            }
        }

        return false;
    }

    /** Leagues, seed times and answers. A team's can be on every one of its rows, so the first is kept */
    private function fill(stdClass $node, string $kind, array $cells, int $row): void
    {
        foreach ($this->columns as $column => $field) {
            $cell = $this->tidy($cells[$column] ?? '');

            if (!$field || $cell === '' || $this->fields[$field]['kind'] !== $kind || !$this->fields[$field]['read']) {
                continue;
            }

            ['label' => $label, 'read' => $read] = $this->fields[$field];
            $key = "{$node->item['id']}.$field";
            $value = $read($cell);

            if ($value === null || $value === []) {
                $this->problem($row, "{$label}: “" . Str::limit($cell, 40) . "” isn't one this form has.", $key);
                continue;
            }

            [$part, $id] = [...explode('.', $field), null];
            $now = $id === null ? $node->item[$part] : $node->item[$part][$id] ?? null;

            if (isset($this->rows[$key])) {
                if ($now !== $value) {
                    $this->problem($row, "{$label}: this is different from an earlier row for {$node->item['name']}, which was used.");
                }
                continue;
            }

            $this->rows[$key] = $row;
            $id === null ? $node->item[$part] = $value : $node->item[$part][$id] = $value;
        }
    }

    /** By name: the whole cell, as a name can have a comma in it, or a list of them. Empty if any isn't one */
    private function readLeagues(string $cell): array
    {
        $ids = $this->comp->getLeagues->mapWithKeys(fn ($league) => [mb_strtolower($this->tidy($league->name)) => $league->id]);

        if ($id = $ids[mb_strtolower($cell)] ?? null) {
            return [$id];
        }

        $found = array_map(fn ($name) => $ids[mb_strtolower(trim($name))] ?? null, preg_split('/[,;]/', $cell, flags: PREG_SPLIT_NO_EMPTY));

        return in_array(null, $found, true) ? [] : $found;
    }

    // What's wrong

    /** What would stop it being sent, for anything that came from the list */
    private function check(array $items): void
    {
        foreach ($this->content->problems($items) as $key => $message) {
            [$id, $field] = [...explode('.', $key, 2), ''];
            $row = $this->rows[$key] ?? $this->rows[$id] ?? null;

            if ($row !== null && !isset($this->reported[$key])) {
                $label = $this->fields[$field]['label'] ?? null;
                $this->problem($row, $label ? "$label: $message" : $message);
            }
        }
    }

    private function problem(int $row, string $message, ?string $key = null): void
    {
        $this->problems[] = ['row' => $row, 'message' => $message];

        if ($key) {
            $this->reported[$key] = true;
        }
    }
}
