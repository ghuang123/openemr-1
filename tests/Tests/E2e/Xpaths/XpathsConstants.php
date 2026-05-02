<?php

/**
 * XpathsConstants — shared XPath and CSS selector constants for OpenEMR E2E tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\E2e\Xpaths;

/**
 * Centralised selector strings used across E2E test cases.
 *
 * XPath expressions begin with '//', CSS selectors do not.
 * Panther's waitFor() distinguishes the two automatically.
 */
final class XpathsConstants
{
    /**
     * XPath for the patient demographics iframe (name="pat_{pid}").
     *
     * OpenEMR names patient iframes "pat_{pid}" (e.g. "pat_42") when opened via
     * the finder. This prefix match is used as a fallback when the exact PID is
     * not known. Prefer the exact form //iframe[@name="pat_{pid}"] when possible.
     */
    public const string PATIENT_IFRAME = '//iframe[starts-with(@name,"pat_")]';

    /**
     * XPath for the patient finder iframe (name="fin").
     *
     * Used to locate and switch into the dynamic patient finder pane.
     */
    public const string PATIENT_FINDER_IFRAME = '//iframe[@name="fin"]';

    /**
     * XPath for the currently active navigation tab link.
     *
     * OpenEMR uses Bootstrap nav-item / nav-link markup.  The active tab carries
     * both the "nav-link" and "active" CSS classes on the anchor element.
     */
    public const string ACTIVE_TAB = '//li[contains(@class,"nav-item")]//a[contains(@class,"active")]';
}
