<?php

/**
 * @file classes/components/form/publication/ForTheEditors.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2000-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ForTheEditors
 *
 * @ingroup classes_controllers_form
 *
 * @brief A form during the For the Editors step in the submission wizard
 */

namespace APP\components\forms\submission;

use APP\codelist\Thema;
use APP\publication\Publication;
use APP\section\Section;
use APP\submission\Submission;
use Illuminate\Support\LazyCollection;
use PKP\components\forms\FieldControlledVocab;
use PKP\components\forms\FieldOptions;
use PKP\context\Context;

class ForTheEditors extends \PKP\components\forms\submission\ForTheEditors
{
    /**
     * When the press uses Thema subject categories, the subjects field's
     * description is replaced with the Thema selection guidance shown in the
     * workflow metadata form's tooltip. When Thema is required, the field also
     * disallows free-text entries and its description says so.
     *
     * @param Section[] $series
     */
    public function __construct(string $action, array $locales, Publication $publication, Submission $submission, Context $context, string $suggestionUrlBase, array $series, LazyCollection $categories)
    {
        parent::__construct($action, $locales, $publication, $submission, $context, $suggestionUrlBase, $categories);

        /** @var ?FieldControlledVocab $subjectsField */
        $subjectsField = $this->getField('subjects');
        if ($subjectsField) {
            Thema::configureSubjectsField($subjectsField, $context, false);
        }

        $this->addSeriesField($series, $publication);
    }

    protected function addSeriesField(array $series, Publication $publication): void
    {
        if (empty($series)) {
            return;
        }
        $seriesOptions[] = [
            'value' => '',
            'label' => __('common.none'),
        ];
        /** @var Section $iSeries */
        foreach ($series as $iSeries) {
            $seriesOptions[] = [
                'value' => $iSeries->getId(),
                'label' => $iSeries->getLocalizedFullTitle(),
            ];
        }
        $this->addField(new FieldOptions('seriesId', [
            'label' => __('series.series'),
            'type' => 'radio',
            'options' => $seriesOptions,
            'value' => $publication->getData('seriesId') ?? '',
        ]));
    }
}
