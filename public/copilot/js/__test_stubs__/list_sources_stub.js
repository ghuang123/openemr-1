/*
 * Clinical Co-Pilot — V8c list_sources stub for parallel-development testing.
 *
 * Loaded ONLY when the URL contains `?stub=1` (or any query value beginning
 * with `1`/`true`). Returns hard-coded JSON matching the V8a seed shape so
 * that the V8c sources sub-panel can be built and Panther-tested before V8b's
 * AJAX endpoints land. After V8b merges, copilot-sources.js falls through to
 * the real `?action=list_sources` endpoint.
 *
 * Exposes window.__COPILOT_SOURCES_STUB__.fetch(pid) -> Promise<JSON>.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
(function () {
    'use strict';

    var SEEDED_PAYLOAD_BY_PID = {
        30: {
            sources: [
                {
                    document_id: 11030,
                    filename: 'p30-bosco-lipid-panel.pdf',
                    status: 'retrieved',
                    doc_type_guess: 'lab_pdf',
                    fact_count: 5,
                    extracted_at: '2026-04-30T18:02:11Z',
                    facts: [
                        {
                            test_name: 'Total Cholesterol',
                            value: '232',
                            unit: 'mg/dL',
                            abnormal_flag: 'H',
                            citation: {
                                source_type: 'lab_pdf',
                                source_id: '11030',
                                page_or_section: 'p1 §lipid-panel',
                                field_or_chunk_id: '/tests/0/value',
                                quote_or_value: '232'
                            }
                        },
                        {
                            test_name: 'LDL Cholesterol',
                            value: '162',
                            unit: 'mg/dL',
                            abnormal_flag: 'H',
                            citation: {
                                source_type: 'lab_pdf',
                                source_id: '11030',
                                page_or_section: 'p1 §lipid-panel',
                                field_or_chunk_id: '/tests/1/value',
                                quote_or_value: '162'
                            }
                        },
                        {
                            test_name: 'HDL Cholesterol',
                            value: '38',
                            unit: 'mg/dL',
                            abnormal_flag: 'L',
                            citation: {
                                source_type: 'lab_pdf',
                                source_id: '11030',
                                page_or_section: 'p1 §lipid-panel',
                                field_or_chunk_id: '/tests/2/value',
                                quote_or_value: '38'
                            }
                        },
                        {
                            test_name: 'Triglycerides',
                            value: '188',
                            unit: 'mg/dL',
                            abnormal_flag: 'H',
                            citation: {
                                source_type: 'lab_pdf',
                                source_id: '11030',
                                page_or_section: 'p1 §lipid-panel',
                                field_or_chunk_id: '/tests/3/value',
                                quote_or_value: '188'
                            }
                        },
                        {
                            test_name: 'Non-HDL Cholesterol',
                            value: '194',
                            unit: 'mg/dL',
                            abnormal_flag: 'H',
                            citation: {
                                source_type: 'lab_pdf',
                                source_id: '11030',
                                page_or_section: 'p1 §lipid-panel',
                                field_or_chunk_id: '/tests/4/value',
                                quote_or_value: '194'
                            }
                        }
                    ]
                },
                {
                    document_id: 11031,
                    filename: 'p30-bosco-intake.pdf',
                    status: 'retrieved',
                    doc_type_guess: 'intake_form',
                    fact_count: 3,
                    extracted_at: '2026-04-30T18:03:14Z',
                    facts: [
                        {
                            test_name: 'Allergy: Penicillin',
                            value: 'rash',
                            unit: '',
                            abnormal_flag: 'A',
                            citation: {
                                source_type: 'intake_form',
                                source_id: '11031',
                                page_or_section: 'p1 §allergies',
                                field_or_chunk_id: '/allergies/0',
                                quote_or_value: 'Penicillin — rash (1998)'
                            }
                        },
                        {
                            test_name: 'Medication: Atorvastatin',
                            value: '20 mg daily',
                            unit: '',
                            abnormal_flag: 'N',
                            citation: {
                                source_type: 'intake_form',
                                source_id: '11031',
                                page_or_section: 'p1 §medications',
                                field_or_chunk_id: '/medications/0',
                                quote_or_value: 'Atorvastatin 20 mg PO daily'
                            }
                        },
                        {
                            test_name: 'Family Hx: Coronary Disease',
                            value: 'father, age 58',
                            unit: '',
                            abnormal_flag: 'A',
                            citation: {
                                source_type: 'intake_form',
                                source_id: '11031',
                                page_or_section: 'p2 §family-hx',
                                field_or_chunk_id: '/family_history/0',
                                quote_or_value: 'Father, MI age 58'
                            }
                        }
                    ]
                }
            ],
            new_count: 0,
            retrieved_count: 2
        },
        37: {
            sources: [
                {
                    document_id: 11037,
                    filename: 'p37-bailey-cmp.pdf',
                    status: 'new',
                    doc_type_guess: 'lab_pdf',
                    uploaded_at: '2026-05-03T22:11:08Z'
                }
            ],
            new_count: 1,
            retrieved_count: 0
        },
        39: {
            sources: [],
            new_count: 0,
            retrieved_count: 0
        }
    };

    window.__COPILOT_SOURCES_STUB__ = {
        fetch: function (pid) {
            var key = parseInt(pid, 10);
            var payload = SEEDED_PAYLOAD_BY_PID[key];
            if (!payload) {
                payload = { sources: [], new_count: 0, retrieved_count: 0 };
            }
            return new Promise(function (resolve) {
                /* small delay so the LOADING state is observable in tests */
                setTimeout(function () { resolve(JSON.parse(JSON.stringify(payload))); }, 80);
            });
        },
        attach: function (pid, documentId) {
            return new Promise(function (resolve) {
                setTimeout(function () {
                    resolve({
                        ok: true,
                        fact_count: 4,
                        cache_hit: false,
                        trace_id: 'stub-' + documentId,
                        document_id: documentId,
                        pid: parseInt(pid, 10)
                    });
                }, 120);
            });
        }
    };
})();
