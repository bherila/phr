<?php

namespace App\Support\PHR\Labs;

/**
 * The common lab tests PHR can recognize across laboratories: for each, the LOINC codes that
 * mean it, the names labs print for it, the unit PHR compares it in, and how to convert the
 * other units labs report it in. Everything else about a result is left as its source wrote it;
 * this only says which results are the same measurement.
 *
 * Two entries never share a LOINC code. They may share a name ("Neutrophils" is a percentage on
 * one report and a count on another), and then the unit decides; see {@see LabAnalyteMatcher}.
 *
 * Codes for the same measurement by a different method (an automated and a manual count, AST
 * with and without P-5'-P) are one entry. A different specimen or a different quantity is not:
 * a fingerstick glucose, a urine creatinine and a direct LDL are not the tests named here.
 *
 * Unit factors multiply a value in that unit into the entry's own unit; a pair is a factor and
 * an offset (hemoglobin A1c, IFCC to NGSP). Mass conversions use the molecular weight.
 *
 * This material contains content from LOINC (http://loinc.org). LOINC is copyright © Regenstrief
 * Institute, Inc. and the Logical Observation Identifiers Names and Codes (LOINC) Committee and
 * is available at no cost under the license at http://loinc.org/license. LOINC® is a registered
 * United States trademark of Regenstrief Institute, Inc.
 */
final class LabAnalyteCatalog
{
    /** @var array<string, array{name: string, unit: string, units: array<string, float|array{0: float, 1: float}>, loinc: list<string>, aliases: list<string>, note?: string}> */
    public const array ANALYTES = [
        'wbc' => [
            'name' => 'White blood cells',
            'unit' => '10*3/uL',
            'units' => ['10*3/ul' => 1.0, 'cells/ul' => 0.001],
            'loinc' => ['6690-2', '26464-8', '804-5'],
            'aliases' => ['WBC', 'WBC count', 'White blood cell', 'White blood cells', 'White blood cell count', 'White blood count', 'White cell count', 'Leukocytes', 'Leukocyte count'],
        ],
        'rbc' => [
            'name' => 'Red blood cells',
            'unit' => '10*6/uL',
            'units' => ['10*6/ul' => 1.0],
            'loinc' => ['789-8', '26453-1'],
            'aliases' => ['RBC', 'RBC count', 'Red blood cell', 'Red blood cells', 'Red blood cell count', 'Red cell count', 'Erythrocytes', 'Erythrocyte count'],
        ],
        'hemoglobin' => [
            'name' => 'Hemoglobin',
            'unit' => 'g/dL',
            'units' => ['g/dl' => 1.0, 'g/l' => 0.1, 'mmol/l' => 1.6114],
            'loinc' => ['718-7', '59260-0'],
            'aliases' => ['Hemoglobin', 'Haemoglobin', 'Hgb', 'Hb', 'HGB (Hemoglobin)', 'Hemoglobin (HGB)'],
        ],
        'hematocrit' => [
            'name' => 'Hematocrit',
            'unit' => '%',
            'units' => ['%' => 1.0, 'l/l' => 100.0],
            'loinc' => ['4544-3', '20570-8'],
            'aliases' => ['Hematocrit', 'Haematocrit', 'Hct', 'HCT (Hematocrit)', 'Hematocrit (HCT)'],
        ],
        'mcv' => [
            'name' => 'MCV',
            'unit' => 'fL',
            'units' => ['fl' => 1.0, 'um3' => 1.0],
            'loinc' => ['787-2', '30428-7'],
            'aliases' => ['MCV', 'Mean corpuscular volume', 'Mean cell volume'],
        ],
        'mch' => [
            'name' => 'MCH',
            'unit' => 'pg',
            'units' => ['pg' => 1.0],
            'loinc' => ['785-6', '28539-5'],
            'aliases' => ['MCH', 'Mean corpuscular hemoglobin', 'Mean cell hemoglobin'],
        ],
        'mchc' => [
            'name' => 'MCHC',
            'unit' => 'g/dL',
            'units' => ['g/dl' => 1.0, 'g/l' => 0.1, '%' => 1.0],
            'loinc' => ['786-4', '28540-3'],
            'aliases' => ['MCHC', 'Mean corpuscular hemoglobin concentration', 'Mean cell hemoglobin concentration'],
        ],
        'rdw' => [
            'name' => 'RDW',
            'unit' => '%',
            'units' => ['%' => 1.0],
            'loinc' => ['788-0', '30385-9'],
            'aliases' => ['RDW', 'RDW CV', 'Red cell distribution width', 'Red blood cell distribution width', 'RBC distribution width', 'Erythrocyte distribution width'],
        ],
        'rdw_sd' => [
            'name' => 'RDW-SD',
            'unit' => 'fL',
            'units' => ['fl' => 1.0],
            'loinc' => ['21000-5', '30384-2'],
            'aliases' => ['RDW SD', 'RDW', 'Red cell distribution width SD'],
        ],
        'platelets' => [
            'name' => 'Platelets',
            'unit' => '10*3/uL',
            'units' => ['10*3/ul' => 1.0, 'cells/ul' => 0.001],
            'loinc' => ['777-3', '26515-7'],
            'aliases' => ['Platelets', 'Platelet', 'Platelet count', 'Plt', 'PLT count', 'Thrombocytes'],
        ],
        'mpv' => [
            'name' => 'MPV',
            'unit' => 'fL',
            'units' => ['fl' => 1.0],
            'loinc' => ['32623-1', '28542-9'],
            'aliases' => ['MPV', 'Mean platelet volume'],
        ],
        'neutrophils_pct' => [
            'name' => 'Neutrophils %',
            'unit' => '%',
            'units' => ['%' => 1.0],
            'loinc' => ['770-8', '26511-6'],
            'aliases' => ['Neutrophils', 'Neutrophil', 'Neut', 'Neuts', 'Neutro', 'Neutrophils %', 'Neutrophil %', 'Neut %', 'Neuts %', 'Neutro %', 'Neutrophils percent', 'Neutrophil percent', 'Neut percent', 'Neuts percent', 'Neutro percent', 'Neutrophils relative', 'Neutrophil relative', 'Neut relative', 'Neuts relative', 'Neutro relative'],
        ],
        'neutrophils_abs' => [
            'name' => 'Neutrophils (absolute)',
            'unit' => '10*3/uL',
            'units' => ['10*3/ul' => 1.0, 'cells/ul' => 0.001],
            'loinc' => ['751-8', '26499-4', '753-4'],
            'aliases' => ['Neutrophils', 'Neutrophil', 'Neut', 'Neuts', 'Neutro', 'Absolute Neutrophils', 'Absolute Neutrophil', 'Absolute Neut', 'Absolute Neuts', 'Absolute Neutro', 'Neutrophils absolute', 'Neutrophil absolute', 'Neut absolute', 'Neuts absolute', 'Neutro absolute', 'Neutrophils abs', 'Neutrophil abs', 'Neut abs', 'Neuts abs', 'Neutro abs', 'Abs Neutrophils', 'Abs Neutrophil', 'Abs Neut', 'Abs Neuts', 'Abs Neutro', 'Neutrophils absolute count', 'Neutrophil absolute count', 'Neut absolute count', 'Neuts absolute count', 'Neutro absolute count', 'Absolute Neutrophils count', 'Absolute Neutrophil count', 'Absolute Neut count', 'Absolute Neuts count', 'Absolute Neutro count', 'ANC'],
        ],
        'lymphocytes_pct' => [
            'name' => 'Lymphocytes %',
            'unit' => '%',
            'units' => ['%' => 1.0],
            'loinc' => ['736-9', '26478-8'],
            'aliases' => ['Lymphocytes', 'Lymphocyte', 'Lymphs', 'Lymph', 'Lymphocytes %', 'Lymphocyte %', 'Lymphs %', 'Lymph %', 'Lymphocytes percent', 'Lymphocyte percent', 'Lymphs percent', 'Lymph percent', 'Lymphocytes relative', 'Lymphocyte relative', 'Lymphs relative', 'Lymph relative'],
        ],
        'lymphocytes_abs' => [
            'name' => 'Lymphocytes (absolute)',
            'unit' => '10*3/uL',
            'units' => ['10*3/ul' => 1.0, 'cells/ul' => 0.001],
            'loinc' => ['731-0', '26474-7', '732-8'],
            'aliases' => ['Lymphocytes', 'Lymphocyte', 'Lymphs', 'Lymph', 'Absolute Lymphocytes', 'Absolute Lymphocyte', 'Absolute Lymphs', 'Absolute Lymph', 'Lymphocytes absolute', 'Lymphocyte absolute', 'Lymphs absolute', 'Lymph absolute', 'Lymphocytes abs', 'Lymphocyte abs', 'Lymphs abs', 'Lymph abs', 'Abs Lymphocytes', 'Abs Lymphocyte', 'Abs Lymphs', 'Abs Lymph', 'Lymphocytes absolute count', 'Lymphocyte absolute count', 'Lymphs absolute count', 'Lymph absolute count', 'Absolute Lymphocytes count', 'Absolute Lymphocyte count', 'Absolute Lymphs count', 'Absolute Lymph count', 'ALC'],
        ],
        'monocytes_pct' => [
            'name' => 'Monocytes %',
            'unit' => '%',
            'units' => ['%' => 1.0],
            'loinc' => ['5905-5', '26485-3'],
            'aliases' => ['Monocytes', 'Monocyte', 'Monos', 'Mono', 'Monocytes %', 'Monocyte %', 'Monos %', 'Mono %', 'Monocytes percent', 'Monocyte percent', 'Monos percent', 'Mono percent', 'Monocytes relative', 'Monocyte relative', 'Monos relative', 'Mono relative'],
        ],
        'monocytes_abs' => [
            'name' => 'Monocytes (absolute)',
            'unit' => '10*3/uL',
            'units' => ['10*3/ul' => 1.0, 'cells/ul' => 0.001],
            'loinc' => ['742-7', '26484-6', '743-5'],
            'aliases' => ['Monocytes', 'Monocyte', 'Monos', 'Mono', 'Absolute Monocytes', 'Absolute Monocyte', 'Absolute Monos', 'Absolute Mono', 'Monocytes absolute', 'Monocyte absolute', 'Monos absolute', 'Mono absolute', 'Monocytes abs', 'Monocyte abs', 'Monos abs', 'Mono abs', 'Abs Monocytes', 'Abs Monocyte', 'Abs Monos', 'Abs Mono', 'Monocytes absolute count', 'Monocyte absolute count', 'Monos absolute count', 'Mono absolute count', 'Absolute Monocytes count', 'Absolute Monocyte count', 'Absolute Monos count', 'Absolute Mono count'],
        ],
        'eosinophils_pct' => [
            'name' => 'Eosinophils %',
            'unit' => '%',
            'units' => ['%' => 1.0],
            'loinc' => ['713-8', '26450-7'],
            'aliases' => ['Eosinophils', 'Eosinophil', 'Eos', 'Eosinophils %', 'Eosinophil %', 'Eos %', 'Eosinophils percent', 'Eosinophil percent', 'Eos percent', 'Eosinophils relative', 'Eosinophil relative', 'Eos relative'],
        ],
        'eosinophils_abs' => [
            'name' => 'Eosinophils (absolute)',
            'unit' => '10*3/uL',
            'units' => ['10*3/ul' => 1.0, 'cells/ul' => 0.001],
            'loinc' => ['711-2', '26449-9', '712-0'],
            'aliases' => ['Eosinophils', 'Eosinophil', 'Eos', 'Absolute Eosinophils', 'Absolute Eosinophil', 'Absolute Eos', 'Eosinophils absolute', 'Eosinophil absolute', 'Eos absolute', 'Eosinophils abs', 'Eosinophil abs', 'Eos abs', 'Abs Eosinophils', 'Abs Eosinophil', 'Abs Eos', 'Eosinophils absolute count', 'Eosinophil absolute count', 'Eos absolute count', 'Absolute Eosinophils count', 'Absolute Eosinophil count', 'Absolute Eos count'],
        ],
        'basophils_pct' => [
            'name' => 'Basophils %',
            'unit' => '%',
            'units' => ['%' => 1.0],
            'loinc' => ['706-2', '30180-4'],
            'aliases' => ['Basophils', 'Basophil', 'Basos', 'Baso', 'Basophils %', 'Basophil %', 'Basos %', 'Baso %', 'Basophils percent', 'Basophil percent', 'Basos percent', 'Baso percent', 'Basophils relative', 'Basophil relative', 'Basos relative', 'Baso relative'],
        ],
        'basophils_abs' => [
            'name' => 'Basophils (absolute)',
            'unit' => '10*3/uL',
            'units' => ['10*3/ul' => 1.0, 'cells/ul' => 0.001],
            'loinc' => ['704-7', '26444-0', '705-4'],
            'aliases' => ['Basophils', 'Basophil', 'Basos', 'Baso', 'Absolute Basophils', 'Absolute Basophil', 'Absolute Basos', 'Absolute Baso', 'Basophils absolute', 'Basophil absolute', 'Basos absolute', 'Baso absolute', 'Basophils abs', 'Basophil abs', 'Basos abs', 'Baso abs', 'Abs Basophils', 'Abs Basophil', 'Abs Basos', 'Abs Baso', 'Basophils absolute count', 'Basophil absolute count', 'Basos absolute count', 'Baso absolute count', 'Absolute Basophils count', 'Absolute Basophil count', 'Absolute Basos count', 'Absolute Baso count'],
        ],
        'immature_granulocytes_pct' => [
            'name' => 'Immature granulocytes %',
            'unit' => '%',
            'units' => ['%' => 1.0],
            'loinc' => ['71695-1', '38518-7'],
            'aliases' => ['Immature granulocytes', 'Immature grans', 'Immature gran', 'IG', 'Immature granulocytes %', 'Immature grans %', 'Immature gran %', 'IG %', 'Immature granulocytes percent', 'Immature grans percent', 'Immature gran percent', 'IG percent', 'Immature granulocytes relative', 'Immature grans relative', 'Immature gran relative', 'IG relative'],
        ],
        'immature_granulocytes_abs' => [
            'name' => 'Immature granulocytes (absolute)',
            'unit' => '10*3/uL',
            'units' => ['10*3/ul' => 1.0, 'cells/ul' => 0.001],
            'loinc' => ['53115-2'],
            'aliases' => ['Immature granulocytes', 'Immature grans', 'Immature gran', 'IG', 'Absolute Immature granulocytes', 'Absolute Immature grans', 'Absolute Immature gran', 'Absolute IG', 'Immature granulocytes absolute', 'Immature grans absolute', 'Immature gran absolute', 'IG absolute', 'Immature granulocytes abs', 'Immature grans abs', 'Immature gran abs', 'IG abs', 'Abs Immature granulocytes', 'Abs Immature grans', 'Abs Immature gran', 'Abs IG', 'Immature granulocytes absolute count', 'Immature grans absolute count', 'Immature gran absolute count', 'IG absolute count', 'Absolute Immature granulocytes count', 'Absolute Immature grans count', 'Absolute Immature gran count', 'Absolute IG count'],
        ],
        'glucose' => [
            'name' => 'Glucose',
            'unit' => 'mg/dL',
            'units' => ['mg/dl' => 1.0, 'mmol/l' => 18.0156],
            'loinc' => ['2345-7', '14749-6'],
            'aliases' => ['Glucose', 'Glucose level', 'Glucose bld', 'Glucose random'],
        ],
        'bun' => [
            'name' => 'Urea nitrogen (BUN)',
            'unit' => 'mg/dL',
            'units' => ['mg/dl' => 1.0, 'mmol/l' => 2.8014],
            'loinc' => ['3094-0', '22664-7'],
            'aliases' => ['BUN', 'Urea nitrogen', 'Urea nitrogen (BUN)', 'Blood urea nitrogen', 'BUN (Blood urea nitrogen)', 'Blood urea nitrogen (BUN)'],
        ],
        'creatinine' => [
            'name' => 'Creatinine',
            'unit' => 'mg/dL',
            'units' => ['mg/dl' => 1.0, 'umol/l' => 0.0113122],
            'loinc' => ['2160-0', '14682-9'],
            'aliases' => ['Creatinine', 'Creatinine level', 'Creat'],
        ],
        'egfr' => [
            'name' => 'eGFR',
            'unit' => 'mL/min/1.73 m2',
            'units' => ['ml/min/1.73m2' => 1.0],
            'loinc' => ['98979-8', '62238-1', '33914-3', '77147-7'],
            'aliases' => ['eGFR', 'GFR estimated', 'Estimated GFR', 'Estimated glomerular filtration rate', 'eGFR CKD-EPI', 'eGFR CKD-EPI 2021', 'eGFR creatinine', 'eGFR (CKD-EPI 2021)', 'eGFR CR'],
            'note' => 'Labs changed the eGFR equation over time (MDRD, CKD-EPI 2009, CKD-EPI 2021), so a step between two results can come from the equation alone.',
        ],
        'bun_creatinine_ratio' => [
            'name' => 'BUN/creatinine ratio',
            'unit' => '',
            'units' => ['' => 1.0, 'mg/mg' => 1.0],
            'loinc' => ['3097-3'],
            'aliases' => ['BUN/Creatinine ratio', 'BUN/Creat ratio', 'BUN/Creatinine', 'Urea nitrogen/creatinine ratio', 'BUN Creat ratio'],
        ],
        'sodium' => [
            'name' => 'Sodium',
            'unit' => 'mmol/L',
            'units' => ['mmol/l' => 1.0, 'meq/l' => 1.0],
            'loinc' => ['2951-2'],
            'aliases' => ['Sodium', 'Na', 'Sodium level', 'Sodium (Na)'],
        ],
        'potassium' => [
            'name' => 'Potassium',
            'unit' => 'mmol/L',
            'units' => ['mmol/l' => 1.0, 'meq/l' => 1.0],
            'loinc' => ['2823-3'],
            'aliases' => ['Potassium', 'K', 'Potassium level', 'Potassium (K)'],
        ],
        'chloride' => [
            'name' => 'Chloride',
            'unit' => 'mmol/L',
            'units' => ['mmol/l' => 1.0, 'meq/l' => 1.0],
            'loinc' => ['2075-0'],
            'aliases' => ['Chloride', 'Cl', 'Chloride level', 'Chloride (Cl)'],
        ],
        'co2' => [
            'name' => 'Carbon dioxide (bicarbonate)',
            'unit' => 'mmol/L',
            'units' => ['mmol/l' => 1.0, 'meq/l' => 1.0],
            'loinc' => ['2028-9', '1963-8'],
            'aliases' => ['CO2', 'Carbon dioxide', 'Carbon dioxide total', 'Total CO2', 'CO2 total', 'Bicarbonate', 'HCO3', 'Carbon dioxide (CO2)', 'Bicarbonate (CO2)', 'CO2 content'],
        ],
        'calcium' => [
            'name' => 'Calcium',
            'unit' => 'mg/dL',
            'units' => ['mg/dl' => 1.0, 'mmol/l' => 4.0078, 'meq/l' => 2.0039],
            'loinc' => ['17861-6', '2000-8'],
            'aliases' => ['Calcium', 'Ca', 'Calcium level', 'Calcium total', 'Total calcium'],
        ],
        'anion_gap' => [
            'name' => 'Anion gap',
            'unit' => 'mmol/L',
            'units' => ['mmol/l' => 1.0, 'meq/l' => 1.0, '' => 1.0],
            'loinc' => ['33037-3', '10466-1'],
            'aliases' => ['Anion gap', 'Anion gap calculated'],
        ],
        'total_protein' => [
            'name' => 'Total protein',
            'unit' => 'g/dL',
            'units' => ['g/dl' => 1.0, 'g/l' => 0.1],
            'loinc' => ['2885-2'],
            'aliases' => ['Total protein', 'Protein total', 'Protein total serum'],
        ],
        'albumin' => [
            'name' => 'Albumin',
            'unit' => 'g/dL',
            'units' => ['g/dl' => 1.0, 'g/l' => 0.1],
            'loinc' => ['1751-7', '61151-7', '61152-5'],
            'aliases' => ['Albumin', 'Albumin level', 'Alb'],
        ],
        'globulin' => [
            'name' => 'Globulin',
            'unit' => 'g/dL',
            'units' => ['g/dl' => 1.0, 'g/l' => 0.1],
            'loinc' => ['10834-0', '2336-6'],
            'aliases' => ['Globulin', 'Globulin total', 'Globulin calculated', 'Calculated globulin'],
        ],
        'albumin_globulin_ratio' => [
            'name' => 'Albumin/globulin ratio',
            'unit' => '',
            'units' => ['' => 1.0],
            'loinc' => ['1759-0'],
            'aliases' => ['Albumin/Globulin ratio', 'A/G ratio', 'Alb/Glob ratio', 'Albumin/Globulin'],
        ],
        'bilirubin_total' => [
            'name' => 'Total bilirubin',
            'unit' => 'mg/dL',
            'units' => ['mg/dl' => 1.0, 'umol/l' => 0.058466],
            'loinc' => ['1975-2', '14631-6'],
            'aliases' => ['Total bilirubin', 'Bilirubin total', 'Bili total', 'T bili', 'Bilirubin'],
        ],
        'bilirubin_direct' => [
            'name' => 'Direct bilirubin',
            'unit' => 'mg/dL',
            'units' => ['mg/dl' => 1.0, 'umol/l' => 0.058466],
            'loinc' => ['1968-7', '14629-0'],
            'aliases' => ['Direct bilirubin', 'Bilirubin direct', 'Conjugated bilirubin'],
        ],
        'alkaline_phosphatase' => [
            'name' => 'Alkaline phosphatase',
            'unit' => 'U/L',
            'units' => ['u/l' => 1.0],
            'loinc' => ['6768-6'],
            'aliases' => ['Alkaline phosphatase', 'Alk phos', 'Alkaline phos', 'ALP', 'Alkaline phosphatase total'],
        ],
        'ast' => [
            'name' => 'AST',
            'unit' => 'U/L',
            'units' => ['u/l' => 1.0],
            'loinc' => ['1920-8', '30239-8', '88112-8'],
            'aliases' => ['AST', 'AST (SGOT)', 'SGOT', 'SGOT (AST)', 'Aspartate aminotransferase', 'Aspartate transaminase', 'Aspartate aminotransferase (AST)', 'AST (Aspartate aminotransferase)'],
        ],
        'alt' => [
            'name' => 'ALT',
            'unit' => 'U/L',
            'units' => ['u/l' => 1.0],
            'loinc' => ['1742-6', '1743-4', '1744-2'],
            'aliases' => ['ALT', 'ALT (SGPT)', 'SGPT', 'SGPT (ALT)', 'Alanine aminotransferase', 'Alanine transaminase', 'Alanine aminotransferase (ALT)', 'ALT (Alanine aminotransferase)'],
        ],
        'cholesterol' => [
            'name' => 'Total cholesterol',
            'unit' => 'mg/dL',
            'units' => ['mg/dl' => 1.0, 'mmol/l' => 38.665],
            'loinc' => ['2093-3', '14647-2'],
            'aliases' => ['Cholesterol', 'Total cholesterol', 'Cholesterol total', 'Chol'],
        ],
        'triglycerides' => [
            'name' => 'Triglycerides',
            'unit' => 'mg/dL',
            'units' => ['mg/dl' => 1.0, 'mmol/l' => 88.54],
            'loinc' => ['2571-8', '14927-8'],
            'aliases' => ['Triglycerides', 'Triglyceride', 'Trig', 'Trigs'],
        ],
        'hdl' => [
            'name' => 'HDL cholesterol',
            'unit' => 'mg/dL',
            'units' => ['mg/dl' => 1.0, 'mmol/l' => 38.665],
            'loinc' => ['2085-9', '14646-4'],
            'aliases' => ['HDL', 'HDL cholesterol', 'HDL chol', 'Cholesterol HDL', 'HDL-C'],
        ],
        'ldl' => [
            'name' => 'LDL cholesterol',
            'unit' => 'mg/dL',
            'units' => ['mg/dl' => 1.0, 'mmol/l' => 38.665],
            'loinc' => ['13457-7', '2089-1', '22748-8', '39469-2'],
            'aliases' => ['LDL', 'LDL cholesterol', 'LDL chol', 'Cholesterol LDL', 'LDL-C', 'LDL calculated', 'LDL cholesterol calculated', 'LDL cholesterol calc', 'LDL chol calc', 'LDL chol calc (NIH)', 'LDL cholesterol (calc)', 'LDL calc', 'Calculated LDL', 'LDL cholesterol cal'],
        ],
        'ldl_direct' => [
            'name' => 'LDL cholesterol (direct)',
            'unit' => 'mg/dL',
            'units' => ['mg/dl' => 1.0, 'mmol/l' => 38.665],
            'loinc' => ['18262-6', '69419-0'],
            'aliases' => ['LDL direct', 'Direct LDL', 'LDL cholesterol direct', 'LDL chol direct'],
        ],
        'vldl' => [
            'name' => 'VLDL cholesterol',
            'unit' => 'mg/dL',
            'units' => ['mg/dl' => 1.0, 'mmol/l' => 38.665],
            'loinc' => ['13458-5', '2091-7'],
            'aliases' => ['VLDL', 'VLDL cholesterol', 'VLDL cholesterol cal', 'VLDL cholesterol calculated', 'VLDL calculated', 'VLDL calc', 'Cholesterol VLDL'],
        ],
        'non_hdl' => [
            'name' => 'Non-HDL cholesterol',
            'unit' => 'mg/dL',
            'units' => ['mg/dl' => 1.0, 'mmol/l' => 38.665],
            'loinc' => ['43396-1'],
            'aliases' => ['Non HDL cholesterol', 'Non-HDL', 'Non HDL chol', 'Non HDL cholesterol (calc)', 'Cholesterol non HDL', 'Non-HDL cholesterol calculated'],
        ],
        'cholesterol_hdl_ratio' => [
            'name' => 'Cholesterol/HDL ratio',
            'unit' => '',
            'units' => ['' => 1.0],
            'loinc' => ['9830-1'],
            'aliases' => ['Cholesterol/HDL ratio', 'Chol/HDL ratio', 'Chol/HDLC ratio', 'Chol HDL ratio', 'Total cholesterol/HDL ratio', 'T chol/HDL ratio', 'Cholesterol total/HDL ratio'],
        ],
        'hba1c' => [
            'name' => 'Hemoglobin A1c',
            'unit' => '%',
            'units' => ['%' => 1.0, '%oftotalhgb' => 1.0, 'mmol/mol' => [0.09148, 2.152]],
            'loinc' => ['4548-4', '17856-6', '59261-8'],
            'aliases' => ['Hemoglobin A1c', 'HbA1c', 'HgbA1c', 'Hgb A1c', 'Hb A1c', 'A1c', 'Glycohemoglobin', 'Glycated hemoglobin', 'Hemoglobin A1c (HbA1c)', 'Hemoglobin A1c %'],
        ],
        'tsh' => [
            'name' => 'TSH',
            'unit' => 'mIU/L',
            'units' => ['miu/l' => 1.0, 'uiu/ml' => 1.0],
            'loinc' => ['3016-3', '11580-8', '11579-0'],
            'aliases' => ['TSH', 'Thyroid stimulating hormone', 'Thyrotropin', 'TSH 3rd generation', 'TSH w reflex to FT4', 'TSH with reflex', 'TSH reflex', 'TSH with reflex to free T4', 'Thyroid stimulating hormone (TSH)'],
        ],
        'free_t4' => [
            'name' => 'Free T4',
            'unit' => 'ng/dL',
            'units' => ['ng/dl' => 1.0, 'pmol/l' => 0.077687],
            'loinc' => ['3024-7', '14920-3'],
            'aliases' => ['Free T4', 'T4 free', 'FT4', 'Free thyroxine', 'T4 free (direct)', 'Thyroxine free'],
        ],
        'ferritin' => [
            'name' => 'Ferritin',
            'unit' => 'ng/mL',
            'units' => ['ng/ml' => 1.0, 'ug/l' => 1.0],
            'loinc' => ['2276-4'],
            'aliases' => ['Ferritin', 'Ferritin level'],
        ],
        'iron' => [
            'name' => 'Iron',
            'unit' => 'ug/dL',
            'units' => ['ug/dl' => 1.0, 'umol/l' => 5.5845],
            'loinc' => ['2498-4', '14798-3'],
            'aliases' => ['Iron', 'Iron total', 'Total iron'],
        ],
        'tibc' => [
            'name' => 'Iron binding capacity (TIBC)',
            'unit' => 'ug/dL',
            'units' => ['ug/dl' => 1.0, 'umol/l' => 5.5845],
            'loinc' => ['2500-7', '14800-7'],
            'aliases' => ['TIBC', 'Iron binding capacity', 'Total iron binding capacity', 'Iron bind cap (TIBC)', 'Iron binding capacity (TIBC)', 'Total iron binding capacity (TIBC)'],
        ],
        'iron_saturation' => [
            'name' => 'Iron saturation',
            'unit' => '%',
            'units' => ['%' => 1.0],
            'loinc' => ['2502-3'],
            'aliases' => ['Iron saturation', 'Transferrin saturation', '% saturation', 'Iron % saturation', 'TSAT'],
        ],
        'vitamin_d' => [
            'name' => 'Vitamin D, 25-hydroxy',
            'unit' => 'ng/mL',
            'units' => ['ng/ml' => 1.0, 'ug/l' => 1.0, 'nmol/l' => 0.40064],
            'loinc' => ['62292-8'],
            'aliases' => ['Vitamin D 25 hydroxy', 'Vitamin D 25-OH', '25-OH vitamin D', '25 hydroxyvitamin D', 'Vitamin D 25-OH total', 'Vitamin D 25 hydroxy total', 'Vitamin D 25-OH total IA', '25-hydroxy vitamin D', 'Vitamin D total 25 hydroxy'],
        ],
        'vitamin_b12' => [
            'name' => 'Vitamin B12',
            'unit' => 'pg/mL',
            'units' => ['pg/ml' => 1.0, 'ng/l' => 1.0, 'pmol/l' => 1.3554],
            'loinc' => ['2132-9', '14685-2'],
            'aliases' => ['Vitamin B12', 'B12', 'Cobalamin', 'Vit B12', 'Vitamin B12 level'],
        ],
        'folate' => [
            'name' => 'Folate',
            'unit' => 'ng/mL',
            'units' => ['ng/ml' => 1.0, 'ug/l' => 1.0, 'nmol/l' => 0.4414],
            'loinc' => ['2284-8', '14732-2'],
            'aliases' => ['Folate', 'Folic acid', 'Folate serum', 'Folate (folic acid)', 'Folate (folic acid) serum'],
        ],
        'magnesium' => [
            'name' => 'Magnesium',
            'unit' => 'mg/dL',
            'units' => ['mg/dl' => 1.0, 'mmol/l' => 2.4305, 'meq/l' => 1.21525],
            'loinc' => ['19123-9', '2601-3'],
            'aliases' => ['Magnesium', 'Mg', 'Magnesium level'],
        ],
        'phosphate' => [
            'name' => 'Phosphorus',
            'unit' => 'mg/dL',
            'units' => ['mg/dl' => 1.0, 'mmol/l' => 3.0974],
            'loinc' => ['2777-1', '14879-1'],
            'aliases' => ['Phosphorus', 'Phosphate', 'Phos', 'Inorganic phosphorus', 'Phosphate (as phosphorus)'],
        ],
        'uric_acid' => [
            'name' => 'Uric acid',
            'unit' => 'mg/dL',
            'units' => ['mg/dl' => 1.0, 'umol/l' => 0.016811],
            'loinc' => ['3084-1', '14933-6'],
            'aliases' => ['Uric acid', 'Urate'],
        ],
        'ggt' => [
            'name' => 'GGT',
            'unit' => 'U/L',
            'units' => ['u/l' => 1.0],
            'loinc' => ['2324-2'],
            'aliases' => ['GGT', 'Gamma GT', 'Gamma glutamyl transferase', 'GGTP'],
        ],
        'ldh' => [
            'name' => 'LDH',
            'unit' => 'U/L',
            'units' => ['u/l' => 1.0],
            'loinc' => ['2532-0', '14804-9'],
            'aliases' => ['LDH', 'LD', 'Lactate dehydrogenase', 'Lactic dehydrogenase', 'Lactate dehydrogenase (LDH)'],
        ],
        'crp' => [
            'name' => 'C-reactive protein',
            'unit' => 'mg/L',
            'units' => ['mg/l' => 1.0, 'mg/dl' => 10.0],
            'loinc' => ['1988-5'],
            'aliases' => ['CRP', 'C-reactive protein', 'C reactive protein quant', 'C-reactive protein (CRP)'],
        ],
        'hs_crp' => [
            'name' => 'C-reactive protein (high sensitivity)',
            'unit' => 'mg/L',
            'units' => ['mg/l' => 1.0, 'mg/dl' => 10.0],
            'loinc' => ['30522-7'],
            'aliases' => ['hs-CRP', 'hsCRP', 'C-reactive protein cardiac', 'CRP high sensitivity', 'High sensitivity CRP', 'C-reactive protein high sensitivity'],
        ],
        'esr' => [
            'name' => 'Sedimentation rate (ESR)',
            'unit' => 'mm/hr',
            'units' => ['mm/hr' => 1.0],
            'loinc' => ['4537-7', '30341-2'],
            'aliases' => ['ESR', 'Sed rate', 'Sedimentation rate', 'Erythrocyte sedimentation rate', 'Sed rate by modified westergren', 'Sedimentation rate westergren'],
        ],
        'inr' => [
            'name' => 'INR',
            'unit' => '',
            'units' => ['' => 1.0],
            'loinc' => ['6301-6', '34714-6'],
            'aliases' => ['INR', 'PT INR', 'Prothrombin INR', 'INR (International normalized ratio)'],
        ],
        'prothrombin_time' => [
            'name' => 'Prothrombin time',
            'unit' => 's',
            'units' => ['s' => 1.0],
            'loinc' => ['5902-2'],
            'aliases' => ['Prothrombin time', 'PT', 'Protime', 'Prothrombin time (PT)'],
        ],
        'psa' => [
            'name' => 'PSA',
            'unit' => 'ng/mL',
            'units' => ['ng/ml' => 1.0, 'ug/l' => 1.0],
            'loinc' => ['2857-1'],
            'aliases' => ['PSA', 'PSA total', 'Prostate specific antigen', 'Prostate specific Ag', 'Total PSA', 'Prostate specific antigen (PSA)'],
        ],
    ];

    /**
     * Each code's LOINC long common name, checked against the National Library of Medicine's
     * LOINC table. An older import kept a code's display name but not the code, so the name
     * identifies it as surely as the code would.
     *
     * @var array<string, string>
     */
    public const array LOINC_NAMES = [
        '6690-2' => 'Leukocytes [#/volume] in Blood by Automated count',
        '26464-8' => 'Leukocytes [#/volume] in Blood',
        '804-5' => 'Leukocytes [#/volume] in Blood by Manual count',
        '789-8' => 'Erythrocytes [#/volume] in Blood by Automated count',
        '26453-1' => 'Erythrocytes [#/volume] in Blood',
        '718-7' => 'Hemoglobin [Mass/volume] in Blood',
        '59260-0' => 'Hemoglobin [Moles/volume] in Blood',
        '4544-3' => 'Hematocrit [Volume Fraction] of Blood by Automated count',
        '20570-8' => 'Hematocrit [Volume Fraction] of Blood by calculation',
        '787-2' => 'MCV [Entitic mean volume] in Red Blood Cells by Automated count',
        '30428-7' => 'MCV [Entitic mean volume] in Red Blood Cells',
        '785-6' => 'MCH [Entitic mass] by Automated count',
        '28539-5' => 'MCH [Entitic mass]',
        '786-4' => 'MCHC [Entitic Mass/volume] in Red Blood Cells by Automated count',
        '28540-3' => 'MCHC [Entitic Mass/volume] in Red Blood Cells',
        '788-0' => 'Erythrocyte [DistWidth] in Blood by Automated count',
        '30385-9' => 'Erythrocyte [DistWidth] in Blood',
        '21000-5' => 'Deprecated Erythrocyte distribution width [Entitic volume] by Automated count',
        '30384-2' => 'Deprecated Erythrocyte distribution width [Entitic volume]',
        '777-3' => 'Platelets [#/volume] in Blood by Automated count',
        '26515-7' => 'Platelets [#/volume] in Blood',
        '32623-1' => 'Platelet [Entitic mean volume] in Blood by Automated count',
        '28542-9' => 'Platelet [Entitic mean volume] in Blood',
        '770-8' => 'Neutrophils/Leukocytes in Blood by Automated count',
        '26511-6' => 'Neutrophils/Leukocytes in Blood',
        '751-8' => 'Neutrophils [#/volume] in Blood by Automated count',
        '26499-4' => 'Neutrophils [#/volume] in Blood',
        '753-4' => 'Neutrophils [#/volume] in Blood by Manual count',
        '736-9' => 'Lymphocytes/Leukocytes in Blood by Automated count',
        '26478-8' => 'Lymphocytes/Leukocytes in Blood',
        '731-0' => 'Lymphocytes [#/volume] in Blood by Automated count',
        '26474-7' => 'Lymphocytes [#/volume] in Blood',
        '732-8' => 'Lymphocytes [#/volume] in Blood by Manual count',
        '5905-5' => 'Monocytes/Leukocytes in Blood by Automated count',
        '26485-3' => 'Monocytes/Leukocytes in Blood',
        '742-7' => 'Monocytes [#/volume] in Blood by Automated count',
        '26484-6' => 'Monocytes [#/volume] in Blood',
        '743-5' => 'Monocytes [#/volume] in Blood by Manual count',
        '713-8' => 'Eosinophils/Leukocytes in Blood by Automated count',
        '26450-7' => 'Eosinophils/Leukocytes in Blood',
        '711-2' => 'Eosinophils [#/volume] in Blood by Automated count',
        '26449-9' => 'Eosinophils [#/volume] in Blood',
        '712-0' => 'Eosinophils [#/volume] in Blood by Manual count',
        '706-2' => 'Basophils/Leukocytes in Blood by Automated count',
        '30180-4' => 'Basophils/Leukocytes in Blood',
        '704-7' => 'Basophils [#/volume] in Blood by Automated count',
        '26444-0' => 'Basophils [#/volume] in Blood',
        '705-4' => 'Basophils [#/volume] in Blood by Manual count',
        '71695-1' => 'Immature granulocytes/Leukocytes in Blood by Automated count',
        '38518-7' => 'Immature granulocytes/Leukocytes in Blood',
        '53115-2' => 'Immature granulocytes [#/volume] in Blood by Automated count',
        '2345-7' => 'Glucose [Mass/volume] in Serum or Plasma',
        '14749-6' => 'Glucose [Moles/volume] in Serum or Plasma',
        '3094-0' => 'Urea nitrogen [Mass/volume] in Serum or Plasma',
        '22664-7' => 'Urea [Moles/volume] in Serum or Plasma',
        '2160-0' => 'Creatinine [Mass/volume] in Serum or Plasma',
        '14682-9' => 'Creatinine [Moles/volume] in Serum or Plasma',
        '98979-8' => 'Glomerular filtration rate [Volume Rate/Area] in Serum, Plasma or Blood by Creatinine-based formula (CKD-EPI 2021)/1.73 sq M',
        '62238-1' => 'Glomerular filtration rate [Volume Rate/Area] in Serum, Plasma or Blood by Creatinine-based formula (CKD-EPI)/1.73 sq M',
        '33914-3' => 'Glomerular filtration rate [Volume Rate/Area] in Serum or Plasma by Creatinine-based formula (MDRD)/1.73 sq M',
        '77147-7' => 'Glomerular filtration rate [Volume Rate/Area] in Serum, Plasma or Blood by Creatinine-based formula (MDRD)/1.73 sq M',
        '3097-3' => 'Urea nitrogen/Creatinine [Mass Ratio] in Serum or Plasma',
        '2951-2' => 'Sodium [Moles/volume] in Serum or Plasma',
        '2823-3' => 'Potassium [Moles/volume] in Serum or Plasma',
        '2075-0' => 'Chloride [Moles/volume] in Serum or Plasma',
        '2028-9' => 'Carbon dioxide, total [Moles/volume] in Serum or Plasma',
        '1963-8' => 'Bicarbonate [Moles/volume] in Serum or Plasma',
        '17861-6' => 'Calcium [Mass/volume] in Serum or Plasma',
        '2000-8' => 'Calcium [Moles/volume] in Serum or Plasma',
        '33037-3' => 'Anion gap in Serum or Plasma by calculation',
        '10466-1' => 'Anion gap in Serum or Plasma by Calculated.3Ions',
        '2885-2' => 'Protein [Mass/volume] in Serum or Plasma',
        '1751-7' => 'Albumin [Mass/volume] in Serum or Plasma',
        '61151-7' => 'Albumin [Mass/volume] in Serum or Plasma by Bromocresol green (BCG) dye binding method',
        '61152-5' => 'Albumin [Mass/volume] in Serum or Plasma by Bromocresol purple (BCP) dye binding method',
        '10834-0' => 'Globulin [Mass/volume] in Serum by calculation',
        '2336-6' => 'Globulin [Mass/volume] in Serum',
        '1759-0' => 'Albumin/Globulin [Mass Ratio] in Serum or Plasma',
        '1975-2' => 'Bilirubin.total [Mass/volume] in Serum or Plasma',
        '14631-6' => 'Bilirubin.total [Moles/volume] in Serum or Plasma',
        '1968-7' => 'Bilirubin.direct [Mass/volume] in Serum or Plasma',
        '14629-0' => 'Bilirubin.direct [Moles/volume] in Serum or Plasma',
        '6768-6' => 'Alkaline phosphatase [Enzymatic activity/volume] in Serum or Plasma',
        '1920-8' => 'Aspartate aminotransferase [Enzymatic activity/volume] in Serum or Plasma',
        '30239-8' => 'Aspartate aminotransferase [Enzymatic activity/volume] in Serum or Plasma by With P-5\'-P',
        '88112-8' => 'Aspartate aminotransferase [Enzymatic activity/volume] in Serum or Plasma by No addition of P-5\'-P',
        '1742-6' => 'Alanine aminotransferase [Enzymatic activity/volume] in Serum or Plasma',
        '1743-4' => 'Alanine aminotransferase [Enzymatic activity/volume] in Serum or Plasma by With P-5\'-P',
        '1744-2' => 'Alanine aminotransferase [Enzymatic activity/volume] in Serum or Plasma by No addition of P-5\'-P',
        '2093-3' => 'Cholesterol [Mass/volume] in Serum or Plasma',
        '14647-2' => 'Cholesterol [Moles/volume] in Serum or Plasma',
        '2571-8' => 'Triglyceride [Mass/volume] in Serum or Plasma',
        '14927-8' => 'Triglyceride [Moles/volume] in Serum or Plasma',
        '2085-9' => 'Cholesterol in HDL [Mass/volume] in Serum or Plasma',
        '14646-4' => 'Cholesterol in HDL [Moles/volume] in Serum or Plasma',
        '13457-7' => 'Cholesterol in LDL [Mass/volume] in Serum or Plasma by calculation',
        '2089-1' => 'Cholesterol in LDL [Mass/volume] in Serum or Plasma',
        '22748-8' => 'Cholesterol in LDL [Moles/volume] in Serum or Plasma',
        '39469-2' => 'Cholesterol in LDL [Moles/volume] in Serum or Plasma by calculation',
        '18262-6' => 'Cholesterol in LDL [Mass/volume] in Serum or Plasma by Direct assay',
        '69419-0' => 'Cholesterol in LDL [Moles/volume] in Serum or Plasma by Direct assay',
        '13458-5' => 'Cholesterol in VLDL [Mass/volume] in Serum or Plasma by calculation',
        '2091-7' => 'Cholesterol in VLDL [Mass/volume] in Serum or Plasma',
        '43396-1' => 'Cholesterol non HDL [Mass/volume] in Serum or Plasma',
        '9830-1' => 'Cholesterol.total/Cholesterol in HDL [Mass Ratio] in Serum or Plasma',
        '4548-4' => 'Hemoglobin A1c/Hemoglobin.total in Blood',
        '17856-6' => 'Hemoglobin A1c/Hemoglobin.total in Blood by HPLC',
        '59261-8' => 'Hemoglobin A1c/Hemoglobin.total standardized per IFCC-RMP for CDT in Blood',
        '3016-3' => 'Thyrotropin [Units/volume] in Serum or Plasma',
        '11580-8' => 'Thyrotropin [Units/volume] in Serum or Plasma by Detection limit <= 0.005 mIU/L',
        '11579-0' => 'Thyrotropin [Units/volume] in Serum or Plasma by Detection limit <= 0.05 mIU/L',
        '3024-7' => 'Thyroxine (T4) free [Mass/volume] in Serum or Plasma',
        '14920-3' => 'Thyroxine (T4) free [Moles/volume] in Serum or Plasma',
        '2276-4' => 'Ferritin [Mass/volume] in Serum or Plasma',
        '2498-4' => 'Iron [Mass/volume] in Serum or Plasma',
        '14798-3' => 'Iron [Moles/volume] in Serum or Plasma',
        '2500-7' => 'Iron binding capacity [Mass/volume] in Serum or Plasma',
        '14800-7' => 'Iron binding capacity [Moles/volume] in Serum or Plasma',
        '2502-3' => 'Iron saturation [Mass Fraction] in Serum or Plasma',
        '62292-8' => '25-Hydroxyvitamin D3+25-Hydroxyvitamin D2 [Mass/volume] in Serum or Plasma',
        '2132-9' => 'Cobalamin (Vitamin B12) [Mass/volume] in Serum or Plasma',
        '14685-2' => 'Cobalamin (Vitamin B12) [Moles/volume] in Serum or Plasma',
        '2284-8' => 'Folate [Mass/volume] in Serum or Plasma',
        '14732-2' => 'Folate [Moles/volume] in Serum or Plasma',
        '19123-9' => 'Magnesium [Mass/volume] in Serum or Plasma',
        '2601-3' => 'Magnesium [Moles/volume] in Serum or Plasma',
        '2777-1' => 'Phosphate [Mass/volume] in Serum or Plasma',
        '14879-1' => 'Phosphate [Moles/volume] in Serum or Plasma',
        '3084-1' => 'Urate [Mass/volume] in Serum or Plasma',
        '14933-6' => 'Urate [Moles/volume] in Serum or Plasma',
        '2324-2' => 'Gamma glutamyl transferase [Enzymatic activity/volume] in Serum or Plasma',
        '2532-0' => 'Lactate dehydrogenase [Enzymatic activity/volume] in Serum or Plasma',
        '14804-9' => 'Lactate dehydrogenase [Enzymatic activity/volume] in Serum or Plasma by Lactate to pyruvate reaction',
        '1988-5' => 'C reactive protein [Mass/volume] in Serum or Plasma',
        '30522-7' => 'C reactive protein [Mass/volume] in Serum or Plasma by High sensitivity method',
        '4537-7' => 'Erythrocyte [Sedimentation Rate] in Blood by Westergren method',
        '30341-2' => 'Erythrocyte [Sedimentation Rate] in Blood',
        '6301-6' => 'INR in Platelet poor plasma by Coagulation assay',
        '34714-6' => 'INR in Blood by Coagulation assay',
        '5902-2' => 'Prothrombin time (PT)',
        '2857-1' => 'Prostate specific Ag [Mass/volume] in Serum or Plasma',
    ];

    private const array DIFFERENTIAL = [
        'neutrophils_pct', 'neutrophils_abs', 'lymphocytes_pct', 'lymphocytes_abs', 'monocytes_pct', 'monocytes_abs',
        'eosinophils_pct', 'eosinophils_abs', 'basophils_pct', 'basophils_abs', 'immature_granulocytes_pct', 'immature_granulocytes_abs',
    ];

    private const array BASIC_METABOLIC = [
        'glucose', 'bun', 'creatinine', 'egfr', 'bun_creatinine_ratio', 'sodium', 'potassium', 'chloride', 'co2', 'anion_gap', 'calcium',
    ];

    /**
     * The panels shown as a grid, each with its tests in report order. Membership is by test:
     * a sodium belongs to the BMP grid whether it was ordered in a BMP, a CMP or on its own.
     *
     * @var array<string, array{name: string, title: string, analytes: list<string>}>
     */
    public const array PANELS = [
        'cbc' => [
            'name' => 'CBC',
            'title' => 'Complete blood count',
            'analytes' => ['wbc', 'rbc', 'hemoglobin', 'hematocrit', 'mcv', 'mch', 'mchc', 'rdw', 'rdw_sd', 'platelets', 'mpv', ...self::DIFFERENTIAL],
        ],
        'bmp' => ['name' => 'BMP', 'title' => 'Basic metabolic panel', 'analytes' => self::BASIC_METABOLIC],
        'cmp' => [
            'name' => 'CMP',
            'title' => 'Comprehensive metabolic panel',
            'analytes' => [
                ...self::BASIC_METABOLIC, 'total_protein', 'albumin', 'globulin', 'albumin_globulin_ratio',
                'bilirubin_total', 'alkaline_phosphatase', 'ast', 'alt',
            ],
        ],
        'lipid' => [
            'name' => 'Lipids',
            'title' => 'Lipid panel',
            'analytes' => ['cholesterol', 'triglycerides', 'hdl', 'ldl', 'ldl_direct', 'vldl', 'non_hdl', 'cholesterol_hdl_ratio'],
        ],
    ];

    /** What an ordered panel is called on a report, as a pattern over its folded name. */
    private const array PANEL_NAMES = [
        'cbc' => '/^cbc\b|\bcomplete blood count\b/',
        'bmp' => '/^bmp\b|\bbasic metab(?:olic)?\b/',
        'cmp' => '/^cmp\b|\bcomp(?:rehensive)? metab(?:olic)?\b|\bmetabolic panel comprehensive\b/',
        'lipid' => '/^lipids?$|\blipid (?:panel|profile)\b/',
    ];

    /** @return list<string> the panels a test belongs to */
    public static function panelsOf(string $analyte): array
    {
        return array_keys(array_filter(self::PANELS, static fn (array $panel): bool => in_array($analyte, $panel['analytes'], true)));
    }

    /**
     * The LOINC code that says a result reported in a unit is this test, or null when the catalog
     * holds none that agrees with it: LOINC has one code for the mass and another for the moles.
     *
     * @param  string  $unit  as LabUnits::fold() writes it
     */
    public static function codeFor(string $analyte, string $unit): ?string
    {
        $codes = self::ANALYTES[$analyte]['loinc'];
        if (preg_match('/mol|eq/', $unit) !== 1) {
            return $codes[0];
        }
        $molar = array_values(array_filter($codes, static fn (string $code): bool => preg_match('/\[Moles\/volume]|IFCC/', self::LOINC_NAMES[$code]) === 1));

        return $molar[0] ?? (str_contains(self::LOINC_NAMES[$codes[0]], '[Mass/volume]') ? null : $codes[0]);
    }

    /** The panel an ordered test's name says it is, or null when it names none, or more than one. */
    public static function panelNamed(?string $testName): ?string
    {
        $folded = LabAnalyteMatcher::fold($testName);
        $named = array_keys(array_filter(self::PANEL_NAMES, static fn (string $pattern): bool => preg_match($pattern, $folded) === 1));

        return count($named) === 1 ? $named[0] : null;
    }

    /**
     * A value in the analyte's own unit, or null when the unit is not one it is reported in.
     * A converted value is rounded to four significant digits, which is more than any of
     * these tests is measured to; a value already in the unit is returned as it is.
     */
    public static function convert(string $analyte, float $value, ?string $unit): ?float
    {
        $exact = self::convertExactly($analyte, $value, $unit);

        // Unchanged only where it is already in the unit (or is nought).
        return $exact === null || $exact === $value ? $exact : self::significant($exact);
    }

    /** As convert(), before rounding: two values it rounds to one number still differ here. */
    public static function convertExactly(string $analyte, float $value, ?string $unit): ?float
    {
        $factor = self::ANALYTES[$analyte]['units'][LabUnits::fold($unit)] ?? null;
        if ($factor === null) {
            return null;
        }
        [$scale, $offset] = is_array($factor) ? $factor : [$factor, 0.0];

        return $value * $scale + $offset;
    }

    private static function significant(float $value): float
    {
        return $value === 0.0 ? 0.0 : round($value, 3 - (int) floor(log10(abs($value))));
    }
}
