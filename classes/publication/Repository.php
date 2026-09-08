<?php

/**
 * @file classes/publication/Repository.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2000-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class Repository
 *
 * @brief Get publications and information about publications
 */

namespace APP\publication;

use APP\codelist\Thema;
use APP\core\Application;
use APP\facades\Repo;
use APP\file\PublicFileManager;
use APP\monograph\Chapter;
use APP\monograph\ChapterDAO;
use APP\notification\NotificationManager;
use APP\press\Press;
use APP\press\PressDAO;
use APP\publication\enums\VersionStage;
use APP\publicationFormat\IdentificationCodeDAO;
use APP\publicationFormat\MarketDAO;
use APP\publicationFormat\PublicationDateDAO;
use APP\publicationFormat\PublicationFormat;
use APP\publicationFormat\PublicationFormatDAO;
use APP\publicationFormat\PublicationFormatTombstoneManager;
use APP\publicationFormat\SalesRightsDAO;
use APP\submission\Submission;
use Exception;
use Illuminate\Support\Facades\App;
use PKP\context\Context;
use PKP\core\Core;
use PKP\db\DAORegistry;
use PKP\doi\exceptions\DoiException;
use PKP\notification\Notification;
use PKP\observers\events\PublicationVersioned;
use PKP\plugins\Hook;
use PKP\publication\Collector;
use PKP\publication\PKPPublication;
use PKP\submissionFile\SubmissionFile;

class Repository extends \PKP\publication\Repository
{
    /** @copydoc \PKP\submission\Repository::$schemaMap */
    public $schemaMap = maps\Schema::class;

    public function getCollector(): Collector
    {
        return App::makeWith(Collector::class, ['dao' => $this->dao]);
    }

    /**
     * @copydoc PKP\publication\Repository::validate()
     *
     * Thema subject rules are checked here for submitted work. While a
     * submission is still in the wizard they are checked at submit time
     * instead (see \APP\submission\Repository::validateSubmit()), so that the
     * wizard's autosaves are not rejected and the problems are reported on the
     * review step.
     */
    public function validate($publication, array $props, Submission $submission, Context $context): array
    {
        $errors = parent::validate($publication, $props, $submission, $context);

        // Ensure that the specified series exists
        if (isset($props['seriesId'])) {
            $series = Repo::section()->get($props['seriesId']);
            if (!$series) {
                $errors['seriesId'] = [__('publication.invalidSeries')];
            }
        }

        if (isset($props['subjects']) && !$submission->getData('submissionProgress')) {
            $errors = Thema::mergeSubjectsErrors($errors, (new Thema())->getSubjectsErrorsByLocale((array) $props['subjects'], $context));
        }

        return $errors;
    }

    /** @copydoc \PKP\publication\Repository::add() */
    public function add(Publication $publication, false|int|null $submissionStatus = null): int
    {
        $id = parent::add($publication, $submissionStatus);

        $publication = $this->get($id);

        // Create a thumbnail for the cover image
        if ($publication->getData('coverImage')) {
            $submission = Repo::submission()->get($publication->getData('submissionId'));
            $submissionContext = $this->request->getContext();
            if ($submissionContext->getId() !== $submission->getData('contextId')) {
                $submissionContext = app()->get('context')->get($submission->getData('contextId'));
            }

            $supportedLocales = $submission->getPublicationLanguages($submissionContext->getSupportedSubmissionMetadataLocales());
            foreach ($supportedLocales as $localeKey) {
                if (!array_key_exists($localeKey, $publication->getData('coverImage'))) {
                    continue;
                }

                $publicFileManager = new PublicFileManager();
                $coverImage = $publication->getData('coverImage', $localeKey);
                $coverImageFilePath = $publicFileManager->getContextFilesPath($submissionContext->getId()) . '/' . $coverImage['uploadName'];
                $this->makeThumbnail(
                    $coverImageFilePath,
                    $this->getThumbnailFileName($coverImage['uploadName']),
                    $submissionContext->getData('coverThumbnailsMaxWidth'),
                    $submissionContext->getData('coverThumbnailsMaxHeight')
                );
            }
        }

        return $id;
    }

    /** @copydoc \PKP\publication\Repository::version() */
    public function version(Publication $publication, ?VersionStage $versionStage = null, bool $isMinorVersion = true, ?int $submissionStatus = null): int
    {
        // Get some data about the publication being versioned before any changes are made
        $oldPublicationFormats = $publication->getData('publicationFormats');
        $oldAuthors = Repo::author()->getCollector()
            ->filterByPublicationIds([$publication->getId()])
            ->getMany();

        $chapterDao = DAORegistry::getDAO('ChapterDAO'); /** @var ChapterDAO $chapterDao */
        $oldChaptersIterator = $chapterDao->getByPublicationId($publication->getId());
        $oldPublicationId = $publication->getId();
        $submissionId = $publication->getData('submissionId');

        $newId = parent::version($publication, $versionStage, $isMinorVersion, $submissionStatus);

        $newPublication = $this->get($newId);

        $context = Application::get()->getRequest()->getContext();

        $isDoiVersioningEnabled = $context->getData(Context::SETTING_DOI_VERSIONING);

        // Publication Formats (and all associated objects)
        $newSubmissionFiles = [];
        foreach ($oldPublicationFormats as $oldPublicationFormat) {
            $newPublicationFormat = clone $oldPublicationFormat;
            $newPublicationFormat->setData('id', null);
            $newPublicationFormat->setData('publicationId', $newPublication->getId());
            if ($isDoiVersioningEnabled && !$isMinorVersion) {
                $newPublicationFormat->setData('doiId', null);
            }
            Application::getRepresentationDAO()->insertObject($newPublicationFormat);

            // Duplicate publication format metadata
            $metadataDaos = ['IdentificationCodeDAO', 'MarketDAO', 'PublicationDateDAO', 'SalesRightsDAO'];
            foreach ($metadataDaos as $metadataDao) {
                /** @var IdentificationCodeDAO|MarketDAO|PublicationDateDAO|SalesRightsDAO $dao */
                $dao = DAORegistry::getDAO($metadataDao);
                $result = $dao->getByPublicationFormatId($oldPublicationFormat->getId());
                while (!$result->eof()) {
                    $oldObject = $result->next();
                    $newObject = clone $oldObject;
                    $newObject->setData('id', null);
                    $newObject->setData('publicationFormatId', $newPublicationFormat->getId());
                    $dao->insertObject($newObject);
                }
            }

            $submissionFiles = Repo::submissionFile()
                ->getCollector()
                ->filterBySubmissionIds([$submissionId])
                ->filterByAssoc(
                    Application::ASSOC_TYPE_REPRESENTATION,
                    [$oldPublicationFormat->getId()]
                )
                ->getMany();

            // Duplicate publication format files
            foreach ($submissionFiles as $submissionFile) {
                $newSubmissionFile = clone $submissionFile;
                $newSubmissionFile->setData('id', null);
                $newSubmissionFile->setData('assocId', $newPublicationFormat->getId());
                if ($isDoiVersioningEnabled && !$isMinorVersion) {
                    $newSubmissionFile->setData('doiId', null);
                }
                $newSubmissionFileId = Repo::submissionFile()->add($newSubmissionFile);
                $newSubmissionFile = Repo::submissionFile()->get($newSubmissionFileId);
                $newSubmissionFiles[] = $newSubmissionFile;

                $dependentFiles = Repo::submissionFile()
                    ->getCollector()
                    ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])
                    ->filterByAssoc(
                        Application::ASSOC_TYPE_SUBMISSION_FILE,
                        [$submissionFile->getId()]
                    )
                    ->includeDependentFiles()
                    ->getMany();

                foreach ($dependentFiles as $dependentFile) {
                    $newDependentFile = clone $dependentFile;
                    $newDependentFile->setData('id', null);
                    $newDependentFile->setData('assocId', $newSubmissionFile->getId());
                    Repo::submissionFile()->add($newDependentFile);
                }
            }
        }

        // Chapters (and all associated objects)
        $newAuthors = Repo::author()->getCollector()
            ->filterByPublicationIds([$newPublication->getId()])
            ->getMany();

        // Map old author IDs to their duplicated counterparts by position (both lists are
        // ordered by seq, and parent::version() clones authors in that same order) — not by
        // `seq` equality, which isn't unique per author and previously caused every chapter's
        // authors to leak into every other chapter.
        $oldAuthorsList = array_values($oldAuthors->all());
        $newAuthorsList = array_values($newAuthors->all());
        $oldToNewAuthorId = [];
        foreach ($oldAuthorsList as $index => $oldAuthor) {
            if (isset($newAuthorsList[$index])) {
                $oldToNewAuthorId[$oldAuthor->getId()] = $newAuthorsList[$index]->getId();
            }
        }

        while ($oldChapter = $oldChaptersIterator->next()) { /** @var Chapter $oldChapter */
            $newChapter = clone $oldChapter;
            $newChapter->setData('id', null);
            $newChapter->setData('publicationId', $newPublication->getId());
            if ($isDoiVersioningEnabled && !$isMinorVersion) {
                $newChapter->setData('doiId', null);
            }
            $newChapterId = $chapterDao->insertChapter($newChapter);
            $newChapter = $chapterDao->getChapter($newChapterId);

            // Update file chapter associations for new files
            foreach ($newSubmissionFiles as $newSubmissionFile) {
                if ($newSubmissionFile->getChapterId() == $oldChapter->getId()) {
                    Repo::submissionFile()
                        ->edit(
                            $newSubmissionFile,
                            ['chapterId' => $newChapter->getId()]
                        );
                }
            }

            // Link the new chapter's authors using the old chapter's author associations,
            // resolving each old author to its duplicated counterpart via $oldToNewAuthorId.
            $oldChapterAuthors = Repo::author()->getCollector()
                ->filterByChapterId($oldChapter->getId())
                ->filterByPublicationIds([$oldPublicationId])
                ->getMany();
            // Number the new chapter's authors in the order the old chapter reads (seq, then author ID).
            $newSequence = 0;

            foreach ($oldChapterAuthors as $oldChapterAuthor) {
                $newAuthorId = $oldToNewAuthorId[$oldChapterAuthor->getId()] ?? null;
                if ($newAuthorId !== null) {
                    Repo::author()->addToChapter(
                        $newAuthorId,
                        $newChapter->getId(),
                        false,
                        $newSequence++
                    );
                }
            }
        }

        event(new PublicationVersioned($this->get($newId), $publication, Repo::submission()->get($submissionId), $context));

        return $newId;
    }

    /** @copydoc \PKP\publication\Repository::edit() */
    public function edit(Publication $publication, array $params): Publication
    {
        $oldCoverImage = $publication->getData('coverImage');

        $updatedPublication = parent::edit($publication, $params);

        $coverImages = $updatedPublication->getData('coverImage');

        // Create or delete the thumbnail of a cover image
        if (array_key_exists('coverImage', $params)) {
            $publicFileManager = new PublicFileManager();
            $submission = Repo::submission()->get($publication->getData('submissionId'));
            $submissionContext = $this->request->getContext();
            if ($submissionContext->getId() !== $submission->getData('contextId')) {
                $submissionContext = app()->get('context')->get($submission->getData('contextId'));
            }

            foreach ($params['coverImage'] as $localeKey => $newCoverImage) {
                if (is_null($newCoverImage)) {
                    if (empty($oldCoverImage[$localeKey])) {
                        continue;
                    }

                    $coverImageFilePath = $publicFileManager->getContextFilesPath($submission->getData('contextId')) . '/' . $oldCoverImage[$localeKey]['uploadName'];
                    if (!file_exists($coverImageFilePath)) {
                        $publicFileManager->removeContextFile($submission->getData('contextId'), $this->getThumbnailFileName($oldCoverImage[$localeKey]['uploadName']));
                    }

                    // Otherwise generate a new thumbnail if a cover image exists
                } elseif (!empty($newCoverImage) && array_key_exists('temporaryFileId', $newCoverImage)) {
                    $coverImageFilePath = $publicFileManager->getContextFilesPath($submission->getData('contextId')) . '/' . $coverImages[$localeKey]['uploadName'];
                    $this->makeThumbnail(
                        $coverImageFilePath,
                        $this->getThumbnailFileName($coverImages[$localeKey]['uploadName']),
                        $submissionContext->getData('coverThumbnailsMaxWidth'),
                        $submissionContext->getData('coverThumbnailsMaxHeight')
                    );
                }
            }
        }
        return $updatedPublication;
    }

    /** @copydoc \PKP\publication\Repository::publish() */
    public function publish(Publication $publication, false|int|null $submissionStatus = null): void
    {
        Hook::add('Publication::publish::before', [$this, 'addChapterLicense']);
        parent::publish($publication, $submissionStatus);

        $submission = Repo::submission()->get($publication->getData('submissionId'));

        // If this is a new current publication (the "version of record"), then
        // tombstones must be updated to reflect the new publication format entries
        // in the OAI feed
        if ($submission->getData('currentPublicationId') === $publication->getId()) {
            $context = $this->request->getContext();
            if (!$context || $context->getId() !== $submission->getData('contextId')) {
                $context = app()->get('context')->get($submission->getData('contextId'));
            }

            // Remove publication format tombstones for this publication
            $publicationFormatTombstoneMgr = new PublicationFormatTombstoneManager();
            $publicationFormatTombstoneMgr->deleteTombstonesByPublicationId($publication->getId());

            // Create publication format tombstones for any other published versions
            foreach ($submission->getData('publications') as $iPublication) {
                if ($iPublication->getId() !== $publication->getId() && $iPublication->getData('status') === Publication::STATUS_PUBLISHED) {
                    $publicationFormatTombstoneMgr->insertTombstonesByPublicationId($iPublication->getId(), $context);
                }
            }
        }

        // Update notification
        $notificationMgr = new NotificationManager();
        $notificationMgr->updateNotification(
            $this->request,
            [Notification::NOTIFICATION_TYPE_APPROVE_SUBMISSION],
            null,
            Application::ASSOC_TYPE_MONOGRAPH,
            $publication->getData('submissionId')
        );
    }

    /** @copydoc \PKP\publication\Repository::setStatusOnPublish() */
    protected function setStatusOnPublish(Publication $publication): void
    {
        // If the publish date is in the future, set the status to scheduled
        $datePublished = $publication->getData('datePublished');
        if ($datePublished && strtotime($datePublished) > strtotime(Core::getCurrentDate())) {
            $publication->setData('status', Publication::STATUS_SCHEDULED);
        } else {
            $publication->setData('status', Publication::STATUS_PUBLISHED);
        }

        // If there is no publish date, set it
        if (!$publication->getData('datePublished')) {
            $publication->setData('datePublished', Core::getCurrentDate());
        }
    }

    /** @copydoc \PKP\publication\Repository::unpublish() */
    public function unpublish(Publication $publication, false|int|null $submissionStatus = null): void
    {
        parent::unpublish($publication, $submissionStatus);

        $submission = Repo::submission()->get($publication->getData('submissionId'));
        $submissionContext = app()->get('context')->get($submission->getData('contextId'));

        // Create tombstones for this publication
        $publicationFormatTombstoneMgr = new PublicationFormatTombstoneManager();
        $publicationFormatTombstoneMgr->insertTombstonesByPublicationId($publication->getId(), $submissionContext);

        // Delete tombstones for the new current publication
        $currentPublication = null;
        foreach ($submission->getData('publications') as $publication) {
            if ($publication->getId() === $submission->getData('currentPublicationId')) {
                $currentPublication = $publication;
                break;
            }
        }
        if ($currentPublication && $currentPublication->getData('status') === Publication::STATUS_PUBLISHED) {
            $publicationFormatTombstoneMgr->deleteTombstonesByPublicationId($currentPublication->getId());
        }

        // Update notification
        $notificationMgr = new NotificationManager();
        $notificationMgr->updateNotification(
            $this->request,
            [Notification::NOTIFICATION_TYPE_APPROVE_SUBMISSION],
            null,
            Application::ASSOC_TYPE_MONOGRAPH,
            $publication->getData('submissionId')
        );
    }

    /** @copydoc \PKP\publication\Repository::delete() */
    public function delete(Publication $publication, false|int|null $submissionStatus = null): void
    {
        $submission = Repo::submission()->get($publication->getData('submissionId'));
        $context = app()->get('context')->get($submission->getData('contextId'));

        // Delete Publication Formats (and all related objects)
        $publicationFormats = $publication->getData('publicationFormats');
        foreach ($publicationFormats as $publicationFormat) {
            app()->get('publicationFormat')->deleteFormat($publicationFormat, $submission, $context);
        }

        // Delete chapters and assigned chapter authors.
        $chapterDao = DAORegistry::getDAO('ChapterDAO'); /** @var ChapterDAO $chapterDao */
        $chapters = $chapterDao->getByPublicationId($publication->getId());
        while ($chapter = $chapters->next()) { /** @var Chapter $chapter */
            // also removes Chapter Author and file associations
            $chapterDao->deleteObject($chapter);
        }

        parent::delete($publication, $submissionStatus);
    }

    /**
     * Derive a thumbnail filename from the cover image filename
     *
     * book_1_1_cover.png --> book_1_1_cover_t.png
     */
    public function getThumbnailFileName(string $fileName): string
    {
        $pathInfo = pathinfo($fileName);
        return $pathInfo['filename'] . '_t.' . $pathInfo['extension'];
    }

    /**
     * Generate a thumbnail of an image
     *
     * @param string $filePath The full path and name of the file
     * @param int $maxWidth The maximum allowed width of the thumbnail
     * @param int $maxHeight The maximum allowed height of the thumbnail
     */
    public function makeThumbnail(string $filePath, string $thumbFileName, int $maxWidth, int $maxHeight): void
    {
        $pathParts = pathinfo($filePath);
        $thumbFilePath = $pathParts['dirname'] . '/' . $thumbFileName;

        $cover = null;
        switch ($pathParts['extension']) {
            case 'jpg':
                $cover = imagecreatefromjpeg($filePath);
                break;
            case 'png':
                $cover = imagecreatefrompng($filePath);
                break;
            case 'gif':
                $cover = imagecreatefromgif($filePath);
                break;
            case 'webp':
                $cover = imagecreatefromwebp($filePath);
                break;
        }
        if (!isset($cover)) {
            throw new Exception('Can not build thumbnail because the file was not found or the file extension was not recognized.');
        }

        // Calculate the scaling ratio for each dimension.
        $originalSizeArray = getimagesize($filePath);
        $xRatio = min(1, $maxWidth / $originalSizeArray[0]);
        $yRatio = min(1, $maxHeight / $originalSizeArray[1]);

        // Choose the smallest ratio and create the target.
        $ratio = min($xRatio, $yRatio);

        $thumbWidth = round($ratio * $originalSizeArray[0]);
        $thumbHeight = round($ratio * $originalSizeArray[1]);
        $thumb = imagecreatetruecolor($thumbWidth, $thumbHeight);
        imagecopyresampled($thumb, $cover, 0, 0, 0, 0, $thumbWidth, $thumbHeight, $originalSizeArray[0], $originalSizeArray[1]);

        switch ($pathParts['extension']) {
            case 'jpg':
                imagejpeg($thumb, $pathParts['dirname'] . '/' . $thumbFileName);
                break;
            case 'png':
                imagepng($thumb, $pathParts['dirname'] . '/' . $thumbFileName);
                break;
            case 'gif':
                imagegif($thumb, $pathParts['dirname'] . '/' . $thumbFileName);
                break;
            case 'webp':
                imagewebp($thumb, $thumbFilePath);
                break;
        }

        imagedestroy($thumb);
    }

    /**
     * Assign DOIs to a publication's new chapters, formats or files, if DOIs are assigned on item creation
     */
    public function createDoisOnCreation(int $publicationId): void
    {
        $publication = $this->get($publicationId);
        $submission = Repo::submission()->get($publication->getData('submissionId'));
        // Objects added during the submission wizard get their DOIs on submit
        if ($submission->getData('submissionProgress')) {
            return;
        }

        $context = Application::getContextDAO()->getById($submission->getData('contextId'));
        if (Repo::doi()->assignOnItemCreation($context)) {
            $this->createDois($publication);
        }
    }

    /** @copydoc \PKP\publication\Repository::createDois() */
    public function createDois(Publication $publication): array
    {
        $submission = Repo::submission()->get($publication->getData('submissionId'));

        /** @var PressDAO $contextDao */
        $contextDao = Application::getContextDAO();
        /** @var Press $context */
        $context = $contextDao->getById($submission->getData('contextId'));

        $doiCreationFailures = [];

        if ($context->isDoiTypeEnabled(Repo::doi()::TYPE_PUBLICATION) && empty($publication->getData('doiId'))) {
            try {
                $doiId = Repo::doi()->mintPublicationDoi($publication, $submission, $context);
                Repo::publication()->edit($publication, ['doiId' => $doiId]);
            } catch (DoiException $exception) {
                $doiCreationFailures[] = $exception;
            }
        }

        // Chapters
        /** @var Chapter[] $chapters */
        $chapters = $publication->getData('chapters');
        if ($context->isDoiTypeEnabled(Repo::doi()::TYPE_CHAPTER) && !empty($chapters)) {
            /** @var ChapterDAO $chapterDao */
            $chapterDao = DAORegistry::getDAO('ChapterDAO');
            foreach ($chapters as $chapter) {
                if (empty($chapter->getData('doiId')) && $chapter->isPageEnabled()) {
                    try {
                        $doiId = Repo::doi()->mintChapterDoi($chapter, $submission, $context);
                        $chapter->setData('doiId', $doiId);
                        $chapterDao->updateObject($chapter);
                    } catch (DoiException $exception) {
                        $doiCreationFailures[] = $exception;
                    }
                }
            }
        }

        // Publication formats
        $publicationFormats = $publication->getData('publicationFormats');
        if ($context->isDoiTypeEnabled(Repo::doi()::TYPE_REPRESENTATION) && !empty($publicationFormats)) {
            /** @var PublicationFormatDAO $publicationFormatDao */
            $publicationFormatDao = DAORegistry::getDAO('PublicationFormatDAO');
            /** @var PublicationFormat $publicationFormat */
            foreach ($publicationFormats as $publicationFormat) {
                if (empty($publicationFormat->getData('doiId'))) {
                    try {
                        $doiId = Repo::doi()->mintPublicationFormatDoi($publicationFormat, $submission, $context);
                        $publicationFormat->setData('doiId', $doiId);
                        $publicationFormatDao->updateObject($publicationFormat);
                    } catch (DoiException $exception) {
                        $doiCreationFailures[] = $exception;
                    }
                }
            }
        }

        // Submission files
        if ($context->isDoiTypeEnabled(Repo::doi()::TYPE_SUBMISSION_FILE)) {
            // Only the files of this version's publication formats
            $publicationFormatIds = collect($publicationFormats)->map(fn (PublicationFormat $publicationFormat) => $publicationFormat->getId())->all();
            $submissionFiles = empty($publicationFormatIds) ? [] : Repo::submissionFile()
                ->getCollector()
                ->filterBySubmissionIds([$publication->getData('submissionId')])
                ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_PROOF])
                ->filterByAssoc(Application::ASSOC_TYPE_PUBLICATION_FORMAT, $publicationFormatIds)
                ->getMany();

            /** @var SubmissionFile $submissionFile */
            foreach ($submissionFiles as $submissionFile) {
                if (empty($submissionFile->getData('doiId'))) {
                    try {
                        $doiId = Repo::doi()->mintSubmissionFileDoi($submissionFile, $submission, $context);
                        Repo::submissionFile()->edit($submissionFile, ['doiId' => $doiId]);
                    } catch (DoiException $exception) {
                        $doiCreationFailures[] = $exception;
                    }
                }
            }
        }

        return $doiCreationFailures;
    }

    public function addChapterLicense(string $hookName, array $params): bool
    {
        $newPublication = $params[0];
        $publication = $params[1];
        $itsPublished = ($newPublication->getData('status') === PKPPublication::STATUS_PUBLISHED);
        $submission = Repo::submission()->get($publication->getData('submissionId'));

        if ($itsPublished && $submission->getData('workType') === Submission::WORK_TYPE_EDITED_VOLUME) {
            if (!$newPublication->getData('chapterLicenseUrl')) {
                $newPublication->setData('chapterLicenseUrl', $newPublication->getData('licenseUrl'));
            }

            $chapterDao = DAORegistry::getDAO('ChapterDAO'); /** @var ChapterDAO $chapterDao */
            $chaptersIterator = $chapterDao->getByPublicationId($newPublication->getId());

            while ($chapter = $chaptersIterator->next()) { /** @var Chapter $chapter */
                if (!$chapter->getLicenseUrl()) {
                    $chapter->setLicenseUrl($newPublication->getData('chapterLicenseUrl'));
                    $chapterDao->updateLocaleFields($chapter);
                }
            }
        }
        return false;
    }
}
