<?php

/**
 * @file plugins/generic/medra/filter/ArticleMedraXmlFilter.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2000-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ArticleMedraXmlFilter
 *
 * @brief Class that converts an Article as work to a O4DOI XML document.
 */

namespace APP\plugins\generic\medra\filter;

use APP\author\Author;
use APP\core\Application;
use APP\facades\Repo;
use APP\issue\Issue;
use APP\journal\Journal;
use APP\plugins\DOIPubIdExportPlugin;
use APP\plugins\generic\medra\MedraExportDeployment;
use APP\submission\Submission;
use DOMDocument;
use DOMElement;
use Illuminate\Support\LazyCollection;
use PKP\context\Context;
use PKP\core\PKPString;
use PKP\db\DAORegistry;
use PKP\doi\Doi;
use PKP\filter\FilterGroup;
use PKP\galley\Galley;
use PKP\i18n\LocaleConversion;
use PKP\submission\GenreDAO;

class ArticleMedraXmlFilter extends O4DOIXmlFilter
{
    /**
     * Constructor
     * @param FilterGroup $filterGroup
     */
    public function __construct($filterGroup)
    {
        parent::__construct($filterGroup);
        $this->setDisplayName('mEDRA XML article export');
    }

    /**
     * @copydoc O4DOIXmlFilter::isWork()
     */
    public function isWork(Context $context, DOIPubIdExportPlugin $plugin): bool
    {
        return true;
    }

    /**
     *  @copydoc O4DOIXmlFilter::getRootNodeName
     */
    public function getRootNodeName(): string
    {
        return 'ONIXDOISerialArticleWorkRegistrationMessage';
    }

    //
    // Implement template methods from Filter
    //
    /**
     * @see Filter::process()
     * @param Submission|Galley[] $pubObjects
     * @return DOMDocument
     */
    public function &process(&$pubObjects): DOMDocument
    {
        // Create the XML document
        $doc = new DOMDocument('1.0', 'utf-8');
        $doc->preserveWhiteSpace = false;
        $doc->formatOutput = true;

        // Create the root node
        $rootNode = $this->createRootNode($doc, $this->getRootNodeName());
        $doc->appendChild($rootNode);

        // Create and appet the header node and all parts inside it
        $rootNode->appendChild($this->createHeadNode($doc));

        // Create and append the article nodes containing all article information
        foreach ($pubObjects as $pubObject) {
            $rootNode->appendChild($this->createArticleNode($doc, $pubObject));
        }
        return $doc;
    }

    /**
     * Create and return the article (as work or as manifestation) node.
     */
    public function createArticleNode(DOMDocument $doc, Submission|Galley $pubObject): DOMElement
    {
        /** @var MedraExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $cache = $deployment->getCache();
        $plugin = $deployment->getPlugin();
        $request = Application::get()->getRequest();

        if (is_a($pubObject, 'Submission')) {
            $galley = null;
            /** @var Submission $article */
            $article = $pubObject;
            $doiObject = $article->getCurrentPublication()->getData('doiObject');
            if (!$cache->isCached('articles', $article->getId())) {
                $cache->add($article, null);
            }
            $articleNodeName = 'DOISerialArticleWork';
            $workOrProduct = 'Work';
            $epubFormat = self::O4DOI_EPUB_FORMAT_HTML;
        } else {
            /** @var Galley $galley */
            $galley = $pubObject;
            $doiObject = $pubObject->getData('doiObject');
            $publication = Repo::publication()->get($galley->getData('publicationId'));
            if ($cache->isCached('articles', $publication->getData('submissionId'))) {
                /** @var Submission $article */
                $article = $cache->get('articles', $publication->getData('submissionId'));
            } else {
                $article = Repo::submission()->get($publication->getData('submissionId'));
                if ($article && $article->getData('status') === Submission::STATUS_PUBLISHED) {
                    $cache->add($article, null);
                }
            }
            $articleNodeName = 'DOISerialArticleVersion';
            $workOrProduct = 'Product';
            $epubFormat = null;
            $submissionFileId = $galley->getData('submissionFileId');
            if ($submissionFileId && $submissionFile = Repo::submissionFile()->get($submissionFileId)) {
                if ($submissionFile->getData('mimetype') == 'application/pdf') {
                    $epubFormat = self::O4DOI_EPUB_FORMAT_PDF;
                } elseif ($submissionFile->getData('mimetype') == 'text/html') {
                    $epubFormat = self::O4DOI_EPUB_FORMAT_HTML;
                }
            } elseif ($galley->getData('urlRemote')) {
                $epubFormat = self::O4DOI_EPUB_FORMAT_HTML;
            }
        }

        $articleNode = $doc->createElementNS($deployment->getNamespace(), $articleNodeName);

        // Notification type (mandatory)
        $doi = $doiObject->getDoi();
        $notificationType = ($doiObject->getStatus() == Doi::STATUS_REGISTERED ? self::O4DOI_NOTIFICATION_TYPE_NEW : self::O4DOI_NOTIFICATION_TYPE_UPDATE);
        $articleNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'NotificationType', $notificationType));

        // DOI (mandatory)
        $articleNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'DOI', htmlspecialchars($doi, ENT_COMPAT, 'UTF-8')));

        // DOI URL (mandatory)
        $urlPath = [$article->getBestId()];
        if ($galley) {
            $urlPath = [$article->getBestId(), $galley->getBestGalleyId()];
        }
        $dispatcher = $this->getDispatcher($request);
        $url = $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'article', 'view', $urlPath, null, null, true, '');
        if ($plugin->isTestMode($context)) {
            // Change server domain for testing.
            $url = preg_replace('#://[^\s]+/index.php#u', '://example.com/index.php', $url);
        }
        $articleNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'DOIWebsiteLink', $url));

        // Add Collection on the content
        // Collection property="crawler-based"
        $galleysForCollection = $article->getCurrentPublication()->getData('galleys');

        // All full-texts, PDF full-texts and remote galleys for text-mining and as-crawled URL
        $submissionGalleys = $pdfGalleys = $remoteGalleys = [];
        $hasTextMiningCandidate = false;
        // preferred PDF full-text for the as-crawled URL
        $pdfGalleyInArticleLocale = null;
        $genreDao = DAORegistry::getDAO('GenreDAO'); /** @var GenreDAO $genreDao */
        foreach ($galleysForCollection as $galleyForCollection) {
            /** @var Galley $galleyForCollection */
            $submissionFileId = $galleyForCollection->getData('submissionFileId');
            if ($submissionFileId && $galleyForCollectionFile = Repo::submissionFile()->get($submissionFileId)) {
                $genre = $genreDao->getById($galleyForCollectionFile->getData('genreId'));
                if (!$genre->getSupplementary()) {
                    $mimeType = $galleyForCollectionFile->getData('mimetype');
                    $submissionGalleys[] = $galleyForCollection;
                    if ($mimeType == 'application/pdf') {
                        $pdfGalleys[] = $galleyForCollection;
                        if (!$pdfGalleyInArticleLocale && $galleyForCollection->getLocale() == $article->getCurrentPublication()->getData('locale')) {
                            $pdfGalleyInArticleLocale = $galleyForCollection;
                        }
                    }
                    if (!$hasTextMiningCandidate && !str_contains($mimeType, 'audio') && !str_contains($mimeType, 'video')) {
                        $hasTextMiningCandidate = true;
                    }
                }
            } elseif ($galley->getData('urlRemote')) {
                $remoteGalleys[] = $galleyForCollection;
            }
        }

        // as-crawled URLs
        $asCrawledGalleys = [];
        if ($pdfGalleyInArticleLocale) {
            $asCrawledGalleys = [$pdfGalleyInArticleLocale];
        } elseif (!empty($pdfGalleys)) {
            $asCrawledGalleys = [$pdfGalleys[0]];
        } else {
            $asCrawledGalleys = $submissionGalleys;
        }
        // as-crawled URL collection node
        if (!empty($asCrawledGalleys)) {
            $this->appendAsCrawledCollectionNodes($doc, $articleNode, $article, $asCrawledGalleys);
        }
        // text-mining collection node
        $submissionGalleys = array_merge($submissionGalleys, $remoteGalleys);
        if (!empty($submissionGalleys) && $hasTextMiningCandidate) {
            $this->appendTextMiningCollectionNodes($doc, $articleNode, $article, $submissionGalleys);
        }

        $issueId = $article->getCurrentPublication()->getData('issueId');
        if ($cache->isCached('issues', $issueId)) {
            /** @var Issue $issue */
            $issue = $cache->get('issues', $issueId);
        } else {
            $issue = Repo::issue()->get($issueId, $context->getId());
            if ($issue) {
                $cache->add($issue, null);
            }
        }
        $accessRights = null;
        if ($context->getData('publishingMode') == Journal::PUBLISHING_MODE_OPEN) {
            $accessRights = 'openAccess';
        } elseif ($context->getData('publishingMode') == Journal::PUBLISHING_MODE_SUBSCRIPTION) {
            if ($issue->getAccessStatus() == Issue::ISSUE_ACCESS_OPEN) {
                $accessRights = 'openAccess';
            } elseif ($article->getCurrentPublication()->getData('accessStatus') == Submission::ARTICLE_ACCESS_OPEN) {
                $accessRights = 'openAccess';
            }
        }
        $rightsURL = $article->getCurrentPublication()->getData('licenseUrl') ?? $context->getData('licenseUrl');
        if ($accessRights == 'openAccess' || !empty($rightsURL)) {
            $accessIndicatorsNode = $doc->createElementNS($deployment->getNamespace(), 'AccessIndicators');
            if ($accessRights == 'openAccess') {
                $accessIndicatorsNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'FreeToRead'));
            }
            if (!empty($rightsURL)) {
                $accessIndicatorsNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'License', $rightsURL));
            }
            $articleNode->appendChild($accessIndicatorsNode);
        }
        // DOI structural type
        $articleNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'DOIStructuralType', $this->getDOIStructuralType()));

        // Registrant (mandatory)
        $articleNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'RegistrantName', htmlspecialchars($plugin->getSetting($context->getId(), 'registrantName'), ENT_COMPAT, 'UTF-8')));

        // Registration authority (mandatory)
        $articleNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'RegistrationAuthority', 'mEDRA'));

        // WorkIdentifier - proprietary ID
        $pubObjectProprietaryId = $context->getId() . '-' . $article->getCurrentPublication()->getData('issueId') . '-' . $article->getId();
        if ($galley) {
            $pubObjectProprietaryId .= '-g' . $galley->getId();
        }
        $articleNode->appendChild($this->createIdentifierNode($doc, $workOrProduct, self::O4DOI_ID_TYPE_PROPRIETARY, $pubObjectProprietaryId));

        // Issue/journal locale precedence.
        $journalLocalePrecedence = $this->getObjectLocalePrecedence($context, null, null);

        // Serial Publication (mandatory)
        $articleNode->appendChild($this->createSerialPublicationNode($doc, $journalLocalePrecedence, $epubFormat));

        // Journal Issue (mandatory)
        $articleNode->appendChild($this->createJournalIssueNode($doc, $issue, $journalLocalePrecedence));

        // Object locale precedence.
        $objectLocalePrecedence = $this->getObjectLocalePrecedence($context, $article, $galley);

        // Content Item (mandatory for articles)
        $articleNode->appendChild($this->createContentItemNode($doc, $issue, $article, $galley, $doi, $objectLocalePrecedence));
        return $articleNode;
    }

    /**
     * Create a content item node.
     */
    public function createContentItemNode(DOMDocument $doc, Issue $issue, Submission $article, ?Galley $galley, string $pubObjectDoi, array $objectLocalePrecedence): DOMElement
    {
        /** @var MedraExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $plugin = $deployment->getPlugin();
        $contentItemNode = $doc->createElementNS($deployment->getNamespace(), 'ContentItem');

        // Sequence number
        $seq = $article->getCurrentPublication()->getData('seq');
        if ($seq) {
            $contentItemNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'SequenceNumber', $seq));
        }

        // Describe page runs
        $pages = $article->getCurrentPublication()->getPageArray();
        if ($pages) {
            $textItemNode = $doc->createElementNS($deployment->getNamespace(), 'TextItem');
            foreach ($pages as $range) {
                $pageRunNode = $doc->createElementNS($deployment->getNamespace(), 'PageRun');
                $node = $doc->createElementNS($deployment->getNamespace(), 'FirstPageNumber', htmlspecialchars($range[0]));
                $pageRunNode->appendChild($node);
                if (isset($range[1])) {
                    $node = $doc->createElementNS($deployment->getNamespace(), 'LastPageNumber', htmlspecialchars($range[1]));
                    $pageRunNode->appendChild($node);
                }
                $textItemNode->appendChild($pageRunNode);
            }
            $contentItemNode->appendChild($textItemNode);
        }

        // Extent (for article-as-manifestation only)
        if ($galley && !$galley->getData('urlRemote')) {
            $submissionFileId = $galley->getData('submissionFileId');
            if ($submissionFileId && $galleyFile = Repo::submissionFile()->get($submissionFileId)) {
                $path = $galleyFile->getData('path');
                $size = app()->get('file')->fs->fileSize($path);
                $contentItemNode->appendChild($this->createExtentNode($doc, $size));
            }
        }

        // Article Title (mandatory)
        $titles = $this->getTranslationsByPrecedence($article->getCurrentPublication()->getTitles(), $objectLocalePrecedence);
        assert(!empty($titles));
        foreach ($titles as $locale => $title) {
            $localizedSubtitle = $article->getCurrentPublication()->getData('subtitle', $locale);
            $contentItemNode->appendChild($this->createTitleNode($doc, $locale, $title, self::O4DOI_TITLE_TYPE_FULL, $localizedSubtitle));
        }

        // Contributors
        $authors = $article->getCurrentPublication()->getData('authors');
        foreach ($authors as $author) {
            $contentItemNode->appendChild($this->createContributorNode($doc, $author, $objectLocalePrecedence));
        }

        // Language
        $languageCode = LocaleConversion::get3LetterIsoFromLocale($objectLocalePrecedence[0]);
        assert(!empty($languageCode));
        $languageNode = $doc->createElementNS($deployment->getNamespace(), 'Language');
        $languageNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'LanguageRole', self::O4DOI_LANGUAGE_ROLE_LANGUAGE_OF_TEXT));
        $languageNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'LanguageCode', $languageCode));
        $contentItemNode->appendChild($languageNode);

        // Article keywords
        // SubjectClass will be left out here, because we don't know the scheme/classification name
        $allKeywords = $article->getCurrentPublication()->getData('keywords');
        $keywords = $this->getPrimaryTranslation($allKeywords, $objectLocalePrecedence);
        if (!empty($keywords)) {
            $keywords = array_map(static fn ($s) => $s['name'], $keywords);
            foreach ($keywords as $keyword) {
                $contentItemNode->appendChild($this->createSubjectNode($doc, self::O4DOI_SUBJECT_SCHEME_KEYWORDS, $keyword));
            }
        }

        // Object Description 'OtherText'
        $descriptions = $this->getTranslationsByPrecedence($article->getCurrentPublication()->getData('abstract'), $objectLocalePrecedence);
        foreach ($descriptions as $locale => $description) {
            $contentItemNode->appendChild($this->createOtherTextNode($doc, $locale, $description));
        }

        // Article Publication Date
        $datePublished = $article->getCurrentPublication()->getData('datePublished');
        if (!empty($datePublished)) {
            $contentItemNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'PublicationDate', date('Ymd', strtotime($datePublished))));
        }

        // Relations
        // Issue
        if ($plugin->getSetting($context->getId(), 'exportIssuesAs') == self::O4DOI_ISSUE_AS_WORK) {
            // related work:
            // - is part of issue-as-work
            $issueWorkOrProduct = 'Work';
        } else {
            // related product:
            // - is part of issue-as-manifestation
            $issueWorkOrProduct = 'Product';
        }
        $issueProprietaryId = $context->getId() . '-' . $issue->getId();
        $relatedIssueIds = [self::O4DOI_ID_TYPE_PROPRIETARY => $issueProprietaryId];
        $issueDoi = $issue->getStoredPubId('doi');
        if (!empty($issueDoi)) {
            $relatedIssueIds[self::O4DOI_ID_TYPE_DOI] = $issueDoi;
        }
        $relatedIssueNode = $this->createRelatedNode($doc, $issueWorkOrProduct, self::O4DOI_RELATION_IS_PART_OF, $relatedIssueIds);

        // Galleys
        $galleysByArticle = $article->getCurrentPublication()->getData('galleys');
        if (!$galley) { // if exporting object is an article
            $contentItemNode->appendChild($relatedIssueNode);
            // related products:
            // - is manifested in articles-as-manifestation
            foreach ($galleysByArticle as $relatedGalley) {
                $galleyProprietaryId = $context->getId() . '-' . $issue->getId() . '-' . $article->getId() . '-g' . $relatedGalley->getId();
                $relatedGalleyIds = [self::O4DOI_ID_TYPE_PROPRIETARY => $galleyProprietaryId];
                $galleyDoi = $relatedGalley->getStoredPubId('doi');
                if (!empty($galleyDoi)) {
                    $relatedGalleyIds[self::O4DOI_ID_TYPE_DOI] = $galleyDoi;
                }
                $contentItemNode->appendChild($this->createRelatedNode($doc, 'Product', self::O4DOI_RELATION_IS_MANIFESTED_IN, $relatedGalleyIds));
                unset($relatedGalley, $relatedGalleyIds, $galleyProprietaryId, $galleyDoi);
            }
        } else {
            // Include issue-as-work before article-as-work.
            if ($issueWorkOrProduct == 'Work') {
                $contentItemNode->appendChild($relatedIssueNode);
            }

            // related work:
            // - is a manifestation of article-as-work
            $articleProprietaryId = $context->getId() . '-' . $article->getCurrentPublication()->getData('issueId') . '-' . $article->getId();
            $relatedArticleIds = [self::O4DOI_ID_TYPE_PROPRIETARY => $articleProprietaryId];
            $doi = $article->getCurrentPublication()->getDoi();
            if (!empty($doi)) {
                $relatedArticleIds[self::O4DOI_ID_TYPE_DOI] = $doi;
            }
            $contentItemNode->appendChild($this->createRelatedNode($doc, 'Work', self::O4DOI_RELATION_IS_A_MANIFESTATION_OF, $relatedArticleIds));
            unset($relatedArticleIds);

            // Include issue-as-manifestation after article-as-work.
            if ($issueWorkOrProduct == 'Product') {
                $contentItemNode->appendChild($relatedIssueNode);
            }

            // related products:
            foreach ($galleysByArticle as $relatedGalley) {
                $galleyProprietaryId = $context->getId() . '-' . $issue->getId() . '-' . $article->getId() . '-g' . $relatedGalley->getId();
                $relatedGalleyIds = [self::O4DOI_ID_TYPE_PROPRIETARY => $galleyProprietaryId];
                $galleyDoi = $relatedGalley->getDoi();
                if (!empty($galleyDoi)) {
                    $relatedGalleyIds[self::O4DOI_ID_TYPE_DOI] = $galleyDoi;
                }

                // - is a different form of all other articles-as-manifestation
                //   with the same article id and language but different form
                if (
                    $galley->getLocale() == $relatedGalley->getLocale() &&
                        $galley->getLabel() != $relatedGalley->getLabel()
                ) {
                    $contentItemNode->appendChild($this->createRelatedNode($doc, 'Product', self::O4DOI_RELATION_IS_A_DIFFERENT_FORM_OF, $relatedGalleyIds));
                }

                // - is a different language version of all other articles-as-manifestation
                //   with the same article id and form/label but different language
                if (
                    $galley->getLabel() == $relatedGalley->getLabel() &&
                        $galley->getLocale() != $relatedGalley->getLocale()
                ) {
                    $contentItemNode->appendChild($this->createRelatedNode($doc, 'Product', self::O4DOI_RELATION_IS_A_LANGUAGE_VERSION_OF, $relatedGalleyIds));
                }
                unset($relatedGalley, $relatedGalleyIds, $galleyProprietaryId, $galleyDoi);
            }
        }
        // Add citation list (unstructured)
        $parsedCitations = $article->getCurrentPublication()->getData('citations');
        if ($parsedCitations?->isNotEmpty()) {
            $this->appendCitationListNodes($doc, $contentItemNode, $pubObjectDoi, $parsedCitations);
        }

        return $contentItemNode;
    }

    /**
     * Create a contributor node.
     */
    public function createContributorNode(DOMDocument $doc, Author $author, array $objectLocalePrecedence): DOMElement
    {
        /** @var MedraExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $contributorNode = $doc->createElementNS($deployment->getNamespace(), 'Contributor');

        // Sequence number
        $seq = $author->getSequence() ?? 0;
        $seq++; // Sequences must begin with 1, so bump our internal sequence by 1.
        $contributorNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'SequenceNumber', $seq));

        // Contributor role (mandatory)
        $contributorNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'ContributorRole', self::O4DOI_CONTRIBUTOR_ROLE_ACTUAL_AUTHOR));

        // Contributor ORCID
        if ($author->getData('orcid') && $author->hasVerifiedOrcid()) {
            $contributorNode->appendChild($this->createNameIdentifierNode($doc, self::O4DOI_NAME_IDENTIFIER_TYPE_ORCID, $author->getData('orcid')));
        }

        // Person name (mandatory)
        $personName = $author->getFullName(false, false, $objectLocalePrecedence[0]);
        assert(!empty($personName));
        $contributorNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'PersonName', htmlspecialchars($personName, ENT_COMPAT, 'UTF-8')));

        // Inverted person name
        $invertedPersonName = $author->getFullName(false, true, $objectLocalePrecedence[0]);
        assert(!empty($invertedPersonName));
        $contributorNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'PersonNameInverted', htmlspecialchars($invertedPersonName, ENT_COMPAT, 'UTF-8')));

        // Names before key
        $locale = $author->getData('submissionLocale');
        $nameBeforeKey = $author->getLocalizedData(Author::IDENTITY_SETTING_GIVENNAME, $locale);
        assert(!empty($nameBeforeKey));
        $contributorNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'NamesBeforeKey', htmlspecialchars($nameBeforeKey, ENT_COMPAT, 'UTF-8')));

        // Key names
        if (($familyName = $author->getLocalizedData(Author::IDENTITY_SETTING_FAMILYNAME, $locale)) != '') {
            $contributorNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'KeyNames', htmlspecialchars($familyName, ENT_COMPAT, 'UTF-8')));
        } else {
            $contributorNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'KeyNames', htmlspecialchars($personName, ENT_COMPAT, 'UTF-8')));
        }

        // Affiliations and RORs
        $affiliations = $author->getAffiliations();
        if (count($affiliations) > 0) {
            foreach ($author->getAffiliations() as $affiliation) {
                $affiliationNode = $doc->createElementNS($deployment->getNamespace(), 'ProfessionalAffiliation');
                $affiliationName = $affiliation->getLocalizedName($locale);
                if (!empty($affiliationName)) {
                    $affiliationNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'Affiliation', htmlspecialchars($affiliation->getLocalizedName($locale), ENT_COMPAT, 'UTF-8')));
                }
                if ($affiliation->getRor()) {
                    $institutionIdentifierNode = $doc->createElementNS($deployment->getNamespace(), 'InstitutionIdentifier', htmlspecialchars($affiliation->getRor(), ENT_COMPAT, 'UTF-8'));
                    $institutionIdentifierNode->setAttribute('type', 'ror');
                    $affiliationNode->appendChild($institutionIdentifierNode);
                }

                //To avoid creating node of ProfessionalAffiliation if there is no affiliation or no ROR
                if (!empty($affiliationName) || $affiliation->getRor()) {
                    $contributorNode->appendChild($affiliationNode);
                }
            }
        }

        // Biographical note
        $bioNote = $this->getPrimaryTranslation($author->getBiography(null), $objectLocalePrecedence);
        if (!empty($bioNote)) {
            $contributorNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'BiographicalNote', htmlspecialchars(PKPString::html2text($bioNote), ENT_COMPAT, 'UTF-8')));
        }
        return $contributorNode;
    }

    /**
     * Create a subject node
     *
     * @param string $subjectSchemeId O4DOI_SUBJECT_SCHEME_*
     */
    public function createSubjectNode(DOMDocument $doc, string $subjectSchemeId, string $subjectHeadingOrCode, ?string $subjectSchemeName = null): DOMElement
    {
        /** @var MedraExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $subjectNode = $doc->createElementNS($deployment->getNamespace(), 'Subject');

        // Subject Scheme Identifier
        $subjectNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'SubjectSchemeIdentifier', $subjectSchemeId));
        if (is_null($subjectSchemeName)) {
            // Subject Heading
            $subjectNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'SubjectHeadingText', htmlspecialchars($subjectHeadingOrCode, ENT_COMPAT, 'UTF-8')));
        } else {
            // Subject Scheme Name
            $subjectNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'SubjectSchemeName', htmlspecialchars($subjectSchemeName, ENT_COMPAT, 'UTF-8')));
            // Subject Code
            $subjectNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'SubjectCode', htmlspecialchars($subjectHeadingOrCode, ENT_COMPAT, 'UTF-8')));
        }
        return $subjectNode;
    }

    /**
     * Append the collection node 'Collection property="crawler-based"' to the Article data node.
     */
    public function appendAsCrawledCollectionNodes(DOMDocument $doc, DOMElement $articleNode, Submission $article, array $galleys): void
    {
        /** @var MedraExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $request = Application::get()->getRequest();

        $crawlerBasedCollectionNode = $doc->createElementNS($deployment->getNamespace(), 'Collection');
        $crawlerBasedCollectionNode->setAttribute('property', 'crawler-based');
        foreach ($galleys as $crawledGalley) {
            $urlPath = [$article->getBestId(), $crawledGalley->getBestGalleyId()];
            $dispatcher = $this->getDispatcher($request);
            $resourceURL = $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'article', 'download', $urlPath, null, null, true, '');
            $iParadigmsItemNode = $doc->createElementNS($deployment->getNamespace(), 'Item');
            $iParadigmsItemNode->setAttribute('crawler', 'iParadigms');
            $iParadigmsItemNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'Resource', htmlspecialchars($resourceURL)));
            $crawlerBasedCollectionNode->appendChild($iParadigmsItemNode);
        }
        $articleNode->appendChild($crawlerBasedCollectionNode);
    }

    /**
     * Append the collection node 'Collection property="text-mining"' to the Article data node.
     */
    public function appendTextMiningCollectionNodes(DOMDocument $doc, DOMElement $articleNode, Submission $article, array $galleys): void
    {
        /** @var MedraExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $request = Application::get()->getRequest();

        $textMiningCollectionNode = $doc->createElementNS($deployment->getNamespace(), 'Collection');
        $textMiningCollectionNode->setAttribute('property', 'text-mining');
        foreach ($galleys as $galley) { /** @var Galley $galley */
            $submissionFileId = $galley->getData('submissionFileId');
            if ($submissionFileId && $galleyFile = Repo::submissionFile()->get($submissionFileId)) {
                $mimeType = $galleyFile->getData('mimetype');
                if (!str_contains($mimeType, 'audio') && !str_contains($mimeType, 'video')) {
                    $urlPath = [$article->getBestId(), $galley->getBestGalleyId()];
                    $dispatcher = $this->getDispatcher($request);
                    $resourceURL = $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'article', 'download', $urlPath, null, null, true, '');
                    $textMiningItemNode = $doc->createElementNS($deployment->getNamespace(), 'Item');
                    $resourceNode = $doc->createElementNS($deployment->getNamespace(), 'Resource', htmlspecialchars($resourceURL));
                    if (!$galley->getData('urlRemote')) {
                        $resourceNode->setAttribute('mime_type', $mimeType);
                    }
                    $textMiningItemNode->appendChild($resourceNode);
                    $textMiningCollectionNode->appendChild($textMiningItemNode);
                }
            }
        }
        $articleNode->appendChild($textMiningCollectionNode);
    }

    /**
     * Append the CitationList node with unstructured citations to the ContentItem data node.
     */
    public function appendCitationListNodes(DOMDocument $doc, DOMElement $contentItemNode, string $pubObjectDoi, LazyCollection|array $parsedCitations): void
    {
        /** @var MedraExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $medraCitationNamespace = 'http://www.medra.org/DOIMetadata/2.0/Citations';
        $citationListNode = $doc->createElementNS($deployment->getNamespace(), 'cl:CitationList');
        $citationListNode->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cl', $medraCitationNamespace);
        foreach ($parsedCitations as $citation) {
            $articleCitationNode = $doc->createElementNS($medraCitationNamespace, 'ArticleCitation');
            $articleCitationNode->setAttribute('key', $pubObjectDoi . '_ref' . $citation->getData('seq'));
            $unstructuredCitationNode = $doc->createElementNS($medraCitationNamespace, 'UnstructuredCitation');
            $unstructuredCitationNode->appendChild($doc->createTextNode($citation->getData('rawCitation')));
            $articleCitationNode->appendChild($unstructuredCitationNode);
            $citationListNode->appendChild($articleCitationNode);
        }
        $contentItemNode->appendChild($citationListNode);
    }
}
