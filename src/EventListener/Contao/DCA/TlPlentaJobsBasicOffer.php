<?php

declare(strict_types=1);

/**
 * Plenta Jobs Basic Bundle for Contao Open Source CMS
 *
 * @copyright     Copyright (c) 2022-2026, Plenta.io
 * @author        Plenta.io <https://plenta.io>
 * @link          https://github.com/plenta/
 */

namespace Plenta\ContaoJobsBasic\EventListener\Contao\DCA;

use Composer\InstalledVersions;
use Contao\CoreBundle\DataContainer\DataContainerOperation;
use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Contao\CoreBundle\Slug\Slug;
use Contao\CoreBundle\Util\PackageUtil;
use Contao\DataContainer;
use Contao\Input;
use Contao\Message;
use Contao\PageModel;
use Contao\StringUtil;
use Contao\System;
use Exception;
use Plenta\ContaoJobsBasic\Contao\Model\PlentaJobsBasicJobLocationModel;
use Plenta\ContaoJobsBasic\Contao\Model\PlentaJobsBasicOfferModel;
use Plenta\ContaoJobsBasic\Helper\EmploymentType;
use Plenta\ContaoJobsBasic\Helper\NumberHelper;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBagInterface;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment as TwigEnvironment;

class TlPlentaJobsBasicOffer
{
    private const TABLE = 'tl_plenta_jobs_basic_offer';

    private const EMPLOYMENT_TYPE_FILTER = 'employmentTypeFilter';

    protected EmploymentType $employmentTypeHelper;

    private ?array $locationOptions = null;

    protected Slug $slugGenerator;

    protected RequestStack $requestStack;

    protected TwigEnvironment $twig;
    private RouterInterface $router;

    public function __construct(
        EmploymentType  $employmentTypeHelper,
        Slug            $slugGenerator,
        RequestStack    $requestStack,
        TwigEnvironment $twig, RouterInterface $router
    ) {
        $this->employmentTypeHelper = $employmentTypeHelper;
        $this->slugGenerator = $slugGenerator;
        $this->requestStack = $requestStack;
        $this->twig = $twig;
        $this->router = $router;
    }

    /**
     * @param mixed $varValue
     *
     * @throws Exception
     */
    public function aliasSaveCallback($varValue, DataContainer $dc): string
    {
        $lang = null;

        if ('alias' === $dc->inputName) {
            $title = $dc->activeRecord->title;
            $aliasExists = fn (string $alias): bool => PlentaJobsBasicOfferModel::doesAliasExist($alias, (int) $dc->activeRecord->id);
        } else {
            $index = str_replace('translations__alias__', '', $dc->inputName);
            $title = Input::post('translations__title__'.$index);
            $lang = Input::post('translations__language__'.$index);
            $aliasExists = fn (string $alias): bool => PlentaJobsBasicOfferModel::doesAliasExist($alias) || PlentaJobsBasicOfferModel::doesAliasExist($alias, (int) $dc->activeRecord->id, $lang);
        }

        if (empty($varValue)) {
            $rootPages = PageModel::findPublishedRootPages();
            $fallback = null;
            $rootPage = null;

            foreach ($rootPages as $rootP) {
                if ($rootP->fallback) {
                    $fallback = $rootP->id;
                }

                if ($dc->inputName === 'alias' && $rootP->fallback) {
                    $rootPage = $fallback;
                    break;
                }

                if ($rootP->language === $lang) {
                    $rootPage = $rootP->id;
                    break;
                }
            }

            if (empty($rootPage)) {
                $rootPage = $fallback;
            }

            $varValue = $this->slugGenerator->generate(
                $title,
                $rootPage,
                $aliasExists
            );
        } elseif (preg_match('/^[1-9]\d*$/', $varValue)) {
            throw new Exception(sprintf($GLOBALS['TL_LANG']['ERR']['aliasNumeric'], $varValue));
        } elseif ($aliasExists($varValue)) {
            throw new Exception(sprintf($GLOBALS['TL_LANG']['ERR']['aliasExists'], $varValue));
        }

        return $varValue;
    }

    public function jobLocationOptionsCallback(): array
    {
        $jobLocations = PlentaJobsBasicJobLocationModel::findAll() ?? [];

        $return = [];
        foreach ($jobLocations as $jobLocation) {
            $return[$jobLocation->id] = $jobLocation->getRelated('pid')->name.': ';

            if ($jobLocation->title) {
                $return[$jobLocation->id] .= $jobLocation->title;
            }
            elseif ('onPremise' === $jobLocation->jobTypeLocation) {
                $return[$jobLocation->id] .= $jobLocation->streetAddress;

                if ('' !== $jobLocation->addressLocality) {
                    $return[$jobLocation->id] .= ($jobLocation->streetAddress ? ', ' : '').$jobLocation->addressLocality;
                }
            } else {
                $return[$jobLocation->id] .= $GLOBALS['TL_LANG']['MSC']['PLENTA_JOBS']['remote'].' ['.$jobLocation->requirementValue.']';
            }
        }

        return $return;
    }

    public function employmentTypeOptionsCallback(): array
    {
        $employmentTypes = $this->employmentTypeHelper->getEmploymentTypes();

        $return = [];
        foreach ($employmentTypes as $employmentType) {
            $return[$employmentType] = $this->employmentTypeHelper->getEmploymentTypeName($employmentType);
        }

        return $return;
    }

    public function employmentTypeSaveCallback($value, DataContainer $dc): string
    {
        $value = StringUtil::deserialize($value);

        return json_encode($value);
    }

    public function employmentTypeLoadCallback($value, DataContainer $dc): string
    {
        if (null === $value) {
            return serialize([]);
        }

        return serialize(json_decode($value));
    }

    public function applyEmploymentTypeFilter(): void
    {
        $type = $this->getSessionBag()->get('filter')[self::TABLE][self::EMPLOYMENT_TYPE_FILTER] ?? null;

        if ($type) {
            $GLOBALS['TL_DCA'][self::TABLE]['list']['sorting']['filter'][] = ['employmentType LIKE ?', '%"'.$type.'"%'];
        }
    }

    public function employmentTypeFilterPanel(DataContainer $dc): string
    {
        $sessionBag = $this->getSessionBag();
        $session = $sessionBag->all();

        if ('tl_filters' === Input::post('FORM_SUBMIT')) {
            $type = (string) Input::post(self::EMPLOYMENT_TYPE_FILTER);

            if ('' === $type || str_starts_with($type, 'tl_')) {
                unset($session['filter'][self::TABLE][self::EMPLOYMENT_TYPE_FILTER]);
            } else {
                $session['filter'][self::TABLE][self::EMPLOYMENT_TYPE_FILTER] = $type;
            }

            $sessionBag->replace($session);

            return '';
        }

        $active = $session['filter'][self::TABLE][self::EMPLOYMENT_TYPE_FILTER] ?? null;
        $dc->setPanelState(null !== $active);

        $labels = [];

        foreach ($this->getUsedEmploymentTypes() as $type) {
            $labels[$type] = $this->employmentTypeHelper->getEmploymentTypeName($type) ?? $type;
        }

        natcasesort($labels);

        $options = [['value' => 'tl_'.self::EMPLOYMENT_TYPE_FILTER, 'label' => '-', 'selected' => false]];

        foreach ($labels as $type => $label) {
            $options[] = ['value' => $type, 'label' => $label, 'selected' => $type === $active];
        }

        return $this->twig->render('@PlentaContaoJobsBasic/be_plenta_jobs_basic_employment_type_filter.html.twig', [
            'name' => self::EMPLOYMENT_TYPE_FILTER,
            'label' => $GLOBALS['TL_LANG'][self::TABLE]['employmentType'][0],
            'options' => $options,
            'active' => null !== $active,
        ]);
    }

    public function saveCallbackGlobal(DataContainer $dc): void
    {
        if (!$dc instanceof DataContainer) {
            return;
        }

        if (!$dc->activeRecord) {
            return;
        }

        if (null === $dc->activeRecord->datePosted && !empty(Input::post('published'))) {
            $offer = PlentaJobsBasicOfferModel::findByPk($dc->activeRecord->id);
            $offer->datePosted = time();
            $offer->save();
        }
    }

    public function salaryOnLoad($value, DataContainer $dc): string
    {
        $numberHelper = new NumberHelper($dc->activeRecord->salaryCurrency, $this->requestStack->getCurrentRequest()->getLocale());
        $value = $numberHelper->formatNumberFromDbForDCAField((string) $value);

        return $value;
    }

    public function salaryOnSave($value, DataContainer $dc): int
    {
        $numberHelper = new NumberHelper($dc->activeRecord->salaryCurrency, $this->requestStack->getCurrentRequest()->getLocale());

        return $numberHelper->reformatDecimalForDb($value);
    }

    public function onShowInfoCallback(DataContainer $dc = null): void
    {
        $GLOBALS['TL_CSS'][] = 'bundles/plentacontaojobsbasic/dashboard.css';
        $info = $this->twig->render('@PlentaContaoJobsBasic/be_plenta_info.html.twig', [
            'version' => InstalledVersions::getVersion('plenta/contao-jobs-basic-bundle'),
        ]);

        Message::addRaw($info);
    }

    public function getLanguages(): array
    {
        return System::getContainer()->get('contao.intl.locales')->getLanguages();
    }

    #[AsCallback(table: 'tl_plenta_jobs_basic_offer', target: 'list.label.label')]
    public function labelCallback(array $row, string $label): string
    {
        $this->locationOptions ??= $this->jobLocationOptionsCallback();

        $locations = [];

        foreach (StringUtil::deserialize($row['jobLocation'], true) as $id) {
            $locations[] = $this->locationOptions[$id] ?? null;
        }

        $types = [];

        foreach (json_decode((string) $row['employmentType'], true) ?: [] as $type) {
            $types[] = $this->employmentTypeHelper->getEmploymentTypeName($type);
        }

        $lang = $GLOBALS['TL_LANG'][self::TABLE];
        $lines = [];

        if ($locations = array_filter($locations)) {
            $lines[] = $lang['jobLocation'][0].': '.StringUtil::specialchars(implode(', ', $locations));
        }

        if ($types = array_filter($types)) {
            $lines[] = $lang['employmentType'][0].': '.StringUtil::specialchars(implode(', ', $types));
        }

        if (empty($lines)) {
            return $label;
        }

        return $label.'<div class="label-info">'.implode('<br>', $lines).'</div>';
    }

    public function getSerpUrl(PlentaJobsBasicOfferModel $offer): string
    {
        $strSuffix = '/';

        return sprintf(preg_replace('/%(?!s)/', '%%', $strSuffix), $offer->alias ?: $offer->id);
    }

    #[AsCallback(table: 'tl_plenta_jobs_basic_offer', target: 'list.operations.preview.button')]
    public function onPreviewButton(DataContainerOperation $operation)
    {
        $operation->setUrl($this->router->generate('contao_backend_preview', ['jobsBasicOffer' => $operation->getRecord()['id']]));
    }

    /**
     * Returns all employment types that are assigned to at least one job.
     */
    private function getUsedEmploymentTypes(): array
    {
        $values = System::getContainer()
            ->get('database_connection')
            ->fetchFirstColumn('SELECT DISTINCT employmentType FROM '.self::TABLE)
        ;

        $types = array_map(static fn ($json) => json_decode((string) $json, true) ?: [], $values);

        return array_map('strval', array_unique(array_merge(...$types)));
    }

    private function getSessionBag(): AttributeBagInterface
    {
        return $this->requestStack->getSession()->getBag('contao_backend');
    }
}
