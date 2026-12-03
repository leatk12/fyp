<?php

namespace App\Service;

use App\Entity\IndependentAgeAction;
use App\Entity\IndependentAgeRecord;
use Doctrine\ORM\EntityManagerInterface;

final class IndependentAgeReportService
{
    public function __construct(
        private EntityManagerInterface $em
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

        $record = $this->em->getClassMetadata(
            IndependentAgeRecord::class
        );

        $action = $this->em->getClassMetadata(
            IndependentAgeAction::class
        );

        $quote = static fn (string $name): string =>
        $db->quoteIdentifier($name);

        $recordTable = $quote($record->getTableName());
        $actionTable = $quote($action->getTableName());

        $recordId = $quote($record->getColumnName('id'));
        $recordDate = $quote($record->getColumnName('date'));
        $actionDate = $quote($action->getColumnName('date'));

        $recordJoin = $quote('record_id');

        $amount = $quote($action->getColumnName('outcome'));
        $type = $quote($action->getColumnName('outcomeType'));

        $fields = [
            'age',
            'gender',
            'ethnicity',
            'caringResponsibilities',
            'longTermConditionDisability',
            'housing',
            'heardAbout',
            'immigrationStatus',
            'isEnglishFirstLanguage',
            'ward',
            'benefits',
            'permissions',
        ];

        $columns = [];

        foreach ($fields as $field) {
            $columns[] =
                'r.' . $quote($record->getColumnName($field))
                . ' AS ' . $quote($field);
        }

        $select = implode(', ', $columns);

        /*
         * Return one row per registration record.
         * Count actions before joining so registrations and
         * unique people are not duplicated by repeat actions.
         */
        $sql = <<<SQL
            SELECT
                $select,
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
            ])
        );

        /*
         * Headline counts are obtained independently from the
         * demographic row totals.
         *
         * Positive financial outcomes require an amount > 0.
         * NULL, zero and negative amounts are counted as no
         * positive financial outcome recorded.
         *
         * Monetary sums continue to use amounts as entered.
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
                    CASE
                        WHEN $type = 'income' AND $amount > 0
                        THEN 1
                    END
                ) AS income_positive,

                COUNT(
                    CASE
                        WHEN $type = 'income'
                            AND ($amount IS NULL OR $amount <= 0)
                        THEN 1
                    END
                ) AS income_not_positive,

                COUNT(
                    CASE
                        WHEN $type = 'savings' AND $amount > 0
                        THEN 1
                    END
                ) AS savings_positive,

                COUNT(
                    CASE
                        WHEN $type = 'savings'
                            AND ($amount IS NULL OR $amount <= 0)
                        THEN 1
                    END
                ) AS savings_not_positive,

                COUNT(
                    CASE
                        WHEN (
                            $type IS NULL
                            OR $type NOT IN ('income', 'savings')
                        )
                        AND $amount > 0
                        THEN 1
                    END
                ) AS unclassified_positive,

                COUNT(
                    CASE
                        WHEN (
                            $type IS NULL
                            OR $type NOT IN ('income', 'savings')
                        )
                        AND ($amount IS NULL OR $amount <= 0)
                        THEN 1
                    END
                ) AS unclassified_not_positive,

                COALESCE(
                    SUM(
                        CASE
                            WHEN $type = 'income' THEN $amount
                            ELSE 0
                        END
                    ),
                    0
                ) AS income,

                COALESCE(
                    SUM(
                        CASE
                            WHEN $type = 'savings' THEN $amount
                            ELSE 0
                        END
                    ),
                    0
                ) AS savings,

                COALESCE(
                    SUM(
                        CASE
                            WHEN $type IS NULL
                                OR $type NOT IN ('income', 'savings')
                            THEN $amount
                            ELSE 0
                        END
                    ),
                    0
                ) AS unclassified,

                COALESCE(
                    SUM(
                        CASE
                            WHEN $amount IS NOT NULL
                                AND (
                                    $type IS NULL
                                    OR $type NOT IN ('income', 'savings')
                                )
                            THEN 1
                            ELSE 0
                        END
                    ),
                    0
                ) AS unclassified_count,

                COALESCE(
                    SUM(
                        CASE
                            WHEN $amount IS NULL THEN 1
                            ELSE 0
                        END
                    ),
                    0
                ) AS missing_amount_count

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
            throw new \RuntimeException(
                'Could not load report totals.'
            );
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

        $outcomeCounts = [];

        $outcomeCountTotals = [
            'positiveAmount' => 0,
            'noPositiveAmount' => 0,
            'total' => 0,
        ];

        $outcomeTypes = [
            'income' => 'Income',
            'savings' => 'Savings',
            'unclassified' => 'Not classified as Income or Savings',
        ];

        foreach ($outcomeTypes as $key => $label) {
            $positiveAmount = (int) $totals[$key . '_positive'];
            $noPositiveAmount = (int) $totals[$key . '_not_positive'];

            $outcomeCounts[] = [
                'label' => $label,
                'positiveAmount' => $positiveAmount,
                'noPositiveAmount' => $noPositiveAmount,
                'total' => $positiveAmount + $noPositiveAmount,
            ];

            $outcomeCountTotals['positiveAmount'] += $positiveAmount;
            $outcomeCountTotals['noPositiveAmount'] += $noPositiveAmount;
            $outcomeCountTotals['total'] +=
                $positiveAmount + $noPositiveAmount;
        }

        return [
            'registrations' => $expected['registrations'],
            'actions' => $expected['actions'],
            'people' => $expected['people'],

            'income' => $this->formatMoney(
                (string) $totals['income']
            ),

            'savings' => $this->formatMoney(
                (string) $totals['savings']
            ),

            'unclassified' => $this->formatMoney(
                (string) $totals['unclassified']
            ),

            'unclassifiedCount' => (int) $totals['unclassified_count'],
            'missingAmountCount' => (int) $totals['missing_amount_count'],

            'outcomeCounts' => $outcomeCounts,
            'outcomeCountTotals' => $outcomeCountTotals,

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
        return [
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
            'gender' => [
                'title' => 'Gender',
                'choices' => IndependentAgeRecord::GENDER_CHOICES,
            ],
            'ethnicity' => [
                'title' => 'Ethnicity',
                'choices' => IndependentAgeRecord::ETHNICITY_CHOICES,
            ],
            'caringResponsibilities' => [
                'title' => 'Caring responsibilities',
                'kind' => 'boolean',
            ],
            'longTermConditionDisability' => [
                'title' => 'Long-term condition / disability',
                'kind' => 'boolean',
            ],
            'housing' => [
                'title' => 'Housing',
                'choices' => IndependentAgeRecord::HOUSING_CHOICES,
            ],
            'heardAbout' => [
                'title' => 'How people heard about the service',
                'choices' => IndependentAgeRecord::HEAR_ABOUT_CHOICES,
            ],
            'immigrationStatus' => [
                'title' => 'Immigration status',
                'choices' => IndependentAgeRecord::IMMIGRATION_CHOICES,
            ],
            'isEnglishFirstLanguage' => [
                'title' => 'English as first language',
                'kind' => 'boolean',
            ],
            'ward' => [
                'title' => 'Ward',
                'kind' => 'text',
            ],
            'benefits' => [
                'title' => 'Benefits',
                'choices' => IndependentAgeRecord::BENEFIT_CHOICES,
                'multiple' => true,
            ],
            'permissions' => [
                'title' => 'Contact permissions',
                'choices' => IndependentAgeRecord::PERMISSION_CHOICES,
                'multiple' => true,
            ],
        ];
    }

    private function buildDemographics(iterable $records): array
    {
        $definitions = $this->definitions();

        $totals = [
            'registrations' => 0,
            'actions' => 0,
            'people' => 0,
        ];

        $sections = [];

        foreach ($definitions as $field => $definition) {
            $labels = match ($definition['kind'] ?? 'choice') {
                'age' => $definition['labels'],

                'boolean' => [
                    'Yes',
                    'No',
                    'Not recorded',
                ],

                'text' => [
                    'Not recorded',
                ],

                default => [
                    ...array_keys($definition['choices']),
                    !empty($definition['multiple'])
                        ? 'None selected / not recorded'
                        : 'Not recorded',
                ],
            };

            $rows = [];

            foreach ($labels as $label) {
                $rows[$label] = [
                    'registrations' => 0,
                    'actions' => 0,
                    'people' => 0,
                ];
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

                /*
                 * Count category coverage once per record,
                 * regardless of how many options were selected.
                 */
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

            return [
                $text !== '' ? $text : 'Not recorded',
            ];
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

            if ($labels === []) {
                return ['None selected / not recorded'];
            }

            return array_values(array_unique($labels));
        }

        if ($value === null || trim((string) $value) === '') {
            return ['Not recorded'];
        }

        return [
            $lookup[(string) $value]
            ?? 'Other recorded value: ' . (string) $value,
        ];
    }

    /*
     * Format database decimal totals without converting money
     * to floating-point numbers.
     */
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

        $decimals = str_pad(
            $matches[3] ?? '',
            2,
            '0'
        );

        return $matches[1] . $whole . '.' . $decimals;
    }
}