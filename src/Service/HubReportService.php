<?php

namespace App\Service;

use App\Entity\HubAction;
use App\Entity\HubRecord;
use App\Form\HubRecordType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\FormFactoryInterface;

final class HubReportService
{
    public function __construct(
        private EntityManagerInterface $em,
        private FormFactoryInterface $forms
    ) {
    }

    public function generate(
        \DateTimeImmutable $start,
        \DateTimeImmutable $end
    ): array {
        if ($end < $start) {
            throw new \InvalidArgumentException(
                'End date must be on or after start date.'
            );
        }

        $db = $this->em->getConnection();
        $record = $this->em->getClassMetadata(HubRecord::class);
        $action = $this->em->getClassMetadata(HubAction::class);

        $q = static fn (string $name): string =>
        $db->quoteIdentifier($name);

        $recordTable = $q($record->getTableName());
        $actionTable = $q($action->getTableName());

        $recordId = $q($record->getColumnName('id'));
        $recordDate = $q($record->getColumnName('date'));
        $actionDate = $q($action->getColumnName('date'));
        $recordJoin = $q('record_id');
        $amount = $q($action->getColumnName('outcome'));

        $definitions = $this->definitions();
        $columns = [];

        foreach (array_keys($definitions) as $field) {
            $columns[] =
                'r.' . $q($record->getColumnName($field))
                . ' AS ' . $q($field);
        }

        $select = implode(', ', $columns);

        /*
         * Aggregate actions before joining so each registration record
         * appears once, regardless of its number of actions.
         */
        $sql = <<<SQL
            SELECT $select,
                CASE
                    WHEN r.$recordDate BETWEEN :flag_start AND :flag_end
                    THEN 1
                    ELSE 0
                END AS new_registration,
                COALESCE(activity.action_count, 0) AS action_count
            FROM $recordTable r
            LEFT JOIN (
                SELECT
                    $recordJoin AS person_id,
                    COUNT(*) AS action_count
                FROM $actionTable
                WHERE $actionDate BETWEEN :action_start AND :action_end
                GROUP BY $recordJoin
            ) activity ON activity.person_id = r.$recordId
            WHERE
                r.$recordDate BETWEEN :registration_start AND :registration_end
                OR activity.person_id IS NOT NULL
            SQL;

        $demographics = $this->buildDemographics(
            $db->iterateAssociative($sql, [
                'flag_start' => $start->format('Y-m-d'),
                'flag_end' => $end->format('Y-m-d'),
                'action_start' => $start->format('Y-m-d'),
                'action_end' => $end->format('Y-m-d'),
                'registration_start' => $start->format('Y-m-d'),
                'registration_end' => $end->format('Y-m-d'),
            ]),
            $definitions
        );

        /*
         * Obtain headline counts independently so category totals
         * can be checked against them.
         */
        $totalsSql = <<<SQL
            SELECT
                (
                    SELECT COUNT(*)
                    FROM $recordTable
                    WHERE $recordDate
                        BETWEEN :registration_start AND :registration_end
                ) AS registration_count,
                COUNT(*) AS action_count,
                COUNT(DISTINCT $recordJoin) AS people_count,
                COUNT(
                    CASE WHEN $amount > 0 THEN 1 END
                ) AS positive_count,
                COUNT(
                    CASE WHEN $amount IS NULL THEN 1 END
                ) AS blank_count,
                COUNT(
                    CASE WHEN $amount <= 0 THEN 1 END
                ) AS non_positive_count,
                COALESCE(SUM($amount), 0) AS numeric_total
            FROM $actionTable
            WHERE $actionDate BETWEEN :start AND :end
            SQL;

        $totals = $db->fetchAssociative($totalsSql, [
            'start' => $start->format('Y-m-d'),
            'end' => $end->format('Y-m-d'),
            'registration_start' => $start->format('Y-m-d'),
            'registration_end' => $end->format('Y-m-d'),
        ]);

        if ($totals === false) {
            throw new \RuntimeException('Could not load report totals.');
        }

        $expected = [
            'registrations' => (int) $totals['registration_count'],
            'actions' => (int) $totals['action_count'],
            'people' => (int) $totals['people_count'],
        ];

        $sections = $this->reconcileSections(
            $demographics['sections'],
            $expected
        );

        return [
            ...$expected,
            'numericTotal' => $this->formatMoney(
                (string) $totals['numeric_total']
            ),
            'positiveCount' => (int) $totals['positive_count'],
            'blankCount' => (int) $totals['blank_count'],
            'nonPositiveCount' => (int) $totals['non_positive_count'],
            'sections' => $sections,
            'mismatchCount' => count(array_filter(
                $sections,
                static fn (array $section): bool =>
                $section['hasMismatch']
            )),
        ];
    }

    private function definitions(): array
    {
        $definitions = [
            'age' => [
                'title' => 'Age bands',
                'kind' => 'age',
                'labels' => [
                    '0-17',
                    '18-24',
                    '25-34',
                    '35-44',
                    '45-54',
                    '55-64',
                    '65-74',
                    '75-84',
                    '85+',
                    'Not recorded / invalid',
                ],
            ],
        ];

        // Reuse the registration form's current labels and stored values.
        $form = $this->forms->create(
            HubRecordType::class,
            new HubRecord(),
            ['csrf_protection' => false]
        );

        $titles = [
            'gender' => 'Gender',
            'ethnicity' => 'Ethnicity',
            'disability' => 'Disability / health condition',
            'town' => 'Ward',
            'heardAbout' => 'How people heard about the service',
            'supportNeeds' => 'Support requested',
            'lookingForWork' => 'Looking for work',
            'employment' => 'Employment',
            'benefits' => 'Benefits',
            'immigrationStatuses' => 'Immigration status',
            'englishFirstLanguage' => 'English as first language',
            'caringResponsibilities' => 'Caring responsibilities',
            'housing' => 'Housing',
            'greatPlacesConsent' => 'Great Places consent',
            'permissions' => 'Contact permissions',
            'doNotContact' => 'Do not contact',
            'sharingConsent' => 'Information sharing consent',
            'imageConsent' => 'Image consent',
            'eSafetyAgreement' => 'E-Safety agreement',
            'headerChecks' => 'Staff administration checks',
        ];

        $metadata = $this->em->getClassMetadata(HubRecord::class);

        foreach ($titles as $field => $title) {
            $config = $form->get($field)->getConfig();

            $definitions[$field] =
                $metadata->getTypeOfField($field) === 'boolean'
                    ? [
                    'title' => $title,
                    'kind' => 'boolean',
                ]
                    : [
                    'title' => $title,
                    'choices' => $config->getOption('choices'),
                    'multiple' => $config->getOption('multiple'),
                ];
        }

        return $definitions;
    }

    private function buildDemographics(
        iterable $records,
        array $definitions
    ): array {
        $totals = [
            'registrations' => 0,
            'actions' => 0,
            'people' => 0,
        ];

        $sections = [];

        foreach ($definitions as $field => $definition) {
            $labels = match ($definition['kind'] ?? 'choice') {
                'age' => $definition['labels'],
                'boolean' => ['Yes', 'No', 'Not recorded'],
                'text' => ['Not recorded'],
                default => [
                    ...array_keys($definition['choices']),
                    !empty($definition['multiple'])
                        ? 'None selected / not recorded'
                        : 'Not recorded',
                ],
            };

            $rows = [];

            foreach ($labels as $label) {
                $rows[$label] = $totals;
            }

            $sections[$field] = [
                'title' => $definition['title'],
                'multiple' => !empty($definition['multiple']),
                'rows' => $rows,
                'coverage' => [
                    'registrations' => 0,
                    'actions' => 0,
                    'people' => 0,
                ],
            ];
        }

        foreach ($records as $record) {
            $actionCount = (int) $record['action_count'];

            $weights = [
                'registrations' => (int) $record['new_registration'],
                'actions' => $actionCount,
                'people' => $actionCount > 0 ? 1 : 0,
            ];

            foreach ($weights as $cohort => $count) {
                $totals[$cohort] += $count;
            }

            foreach ($definitions as $field => $definition) {
                $labels = $this->labelsFor(
                    $record[$field] ?? null,
                    $definition
                );

                // Count coverage once, even when several options are selected.
                if ($labels !== []) {
                    foreach ($weights as $cohort => $count) {
                        $sections[$field]['coverage'][$cohort] += $count;
                    }
                }

                foreach ($labels as $label) {
                    $sections[$field]['rows'][$label] ??= [
                        'registrations' => 0,
                        'actions' => 0,
                        'people' => 0,
                    ];

                    foreach ($weights as $cohort => $count) {
                        $sections[$field]['rows'][$label][$cohort] += $count;
                    }
                }
            }
        }

        return [
            'totals' => $totals,
            'sections' => array_values($sections),
        ];
    }

    private function reconcileSections(
        array $sections,
        array $expected
    ): array {
        foreach ($sections as &$section) {
            $rowTotals = [
                'registrations' => 0,
                'actions' => 0,
                'people' => 0,
            ];

            foreach ($section['rows'] as $counts) {
                foreach ($rowTotals as $cohort => $unused) {
                    $rowTotals[$cohort] += (int) $counts[$cohort];
                }
            }

            $additionalSelections = [
                'registrations' => 0,
                'actions' => 0,
                'people' => 0,
            ];

            $reconciledTotals = $rowTotals;

            if ($section['multiple']) {
                foreach ($rowTotals as $cohort => $total) {
                    $additionalSelections[$cohort] = max(
                        0,
                        $total - $section['coverage'][$cohort]
                    );

                    $reconciledTotals[$cohort] =
                        $total - $additionalSelections[$cohort];
                }
            }

            $section['rowTotals'] = $rowTotals;
            $section['additionalSelections'] = $additionalSelections;
            $section['reconciledTotals'] = $reconciledTotals;
            $section['checks'] = [];
            $section['hasMismatch'] = false;

            foreach ($expected as $cohort => $expectedCount) {
                $difference =
                    $reconciledTotals[$cohort] - $expectedCount;

                $mismatch = $difference !== 0;

                $section['checks'][$cohort] = [
                    'actual' => $reconciledTotals[$cohort],
                    'expected' => $expectedCount,
                    'difference' => $difference,
                    'mismatch' => $mismatch,
                ];

                $section['hasMismatch'] =
                    $section['hasMismatch'] || $mismatch;
            }
        }

        unset($section);

        return $sections;
    }

    private function labelsFor(
        mixed $value,
        array $definition
    ): array {
        $kind = $definition['kind'] ?? 'choice';

        if ($kind === 'age') {
            if (
                $value === null
                || $value === ''
                || !is_numeric($value)
                || (float) $value < 0
                || (float) $value > 130
            ) {
                return ['Not recorded / invalid'];
            }

            $age = (int) $value;

            $bands = [
                17 => '0-17',
                24 => '18-24',
                34 => '25-34',
                44 => '35-44',
                54 => '45-54',
                64 => '55-64',
                74 => '65-74',
                84 => '75-84',
            ];

            foreach ($bands as $maximum => $label) {
                if ($age <= $maximum) {
                    return [$label];
                }
            }

            return ['85+'];
        }

        if ($kind === 'boolean') {
            return [
                match ($value) {
                    true, 1, '1' => 'Yes',
                    false, 0, '0' => 'No',
                    default => 'Not recorded',
                },
            ];
        }

        if ($kind === 'text') {
            $text = trim((string) $value);

            return [$text !== '' ? $text : 'Not recorded'];
        }

        $lookup = array_flip($definition['choices']);

        if (!empty($definition['multiple'])) {
            if (is_string($value)) {
                $value = json_decode($value, true);
            }

            if (!is_array($value) || $value === []) {
                return ['None selected / not recorded'];
            }

            $labels = [];

            foreach ($value as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $labels[] = $lookup[$item]
                        ?? 'Other recorded value: ' . $item;
                }
            }

            return $labels === []
                ? ['None selected / not recorded']
                : array_values(array_unique($labels));
        }

        if ($value === null || trim((string) $value) === '') {
            return ['Not recorded'];
        }

        return [
            $lookup[(string) $value]
            ?? 'Other recorded value: ' . (string) $value,
        ];
    }

    // Format decimal totals without converting them to floating point.
    private function formatMoney(string $amount): string
    {
        if (!preg_match(
            '/^(-?)(\d+)(?:\.(\d{1,2}))?$/D',
            $amount,
            $matches
        )) {
            throw new \UnexpectedValueException(
                'Unexpected monetary total.'
            );
        }

        $whole = preg_replace(
            '/\B(?=(\d{3})+(?!\d))/',
            ',',
            $matches[2]
        );

        return $matches[1]
            . $whole
            . '.'
            . str_pad($matches[3] ?? '', 2, '0');
    }
}