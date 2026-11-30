import { z } from 'zod'

import { PhrReviewStatusSchema } from '@/phr/types'

/** A visit's or stay's summary for a primary care doctor (#493), as PhrStaySummary builds it. */
const nullableString = z.string().nullable()

function section<T extends z.ZodType>(item: T) {
  return z.object({ items: z.array(item), total: z.number().int() })
}

const SummaryMedicationSchema = z.object({
  id: z.number(),
  name: z.string(),
  regimen: nullableString,
  category: nullableString,
  category_label: nullableString,
  review_status: PhrReviewStatusSchema,
})

const DatedRecordFields = {
  id: z.number(),
  name: z.string(),
  date: nullableString,
  review_status: PhrReviewStatusSchema,
  attached: z.boolean(),
}

export const StaySummaryLabSchema = z.object({
  ...DatedRecordFields,
  panel: nullableString,
  value: nullableString,
  unit: nullableString,
  abnormal_flag: nullableString,
  reference_range: nullableString,
})

export const StaySummaryVitalSchema = z.object({ ...DatedRecordFields, value: nullableString, unit: nullableString })

export const StaySummaryProcedureSchema = z.object({ ...DatedRecordFields, status: nullableString, performer_name: nullableString })

export const StaySummaryDocumentSchema = z.object({
  id: z.number(),
  title: z.string(),
  document_type: z.string(),
  document_type_label: z.string(),
  date: nullableString,
  author_name: nullableString,
  review_status: PhrReviewStatusSchema,
})

export const StaySummarySchema = z.object({
  title: z.string(),
  generated_at: z.string(),
  patient: z.object({ id: z.number(), name: z.string(), birth_date: nullableString }),
  stay: z.object({
    id: z.number(),
    review_status: PhrReviewStatusSchema,
    visit_type: nullableString,
    visit_date: nullableString,
    started_at: nullableString,
    ended_at: nullableString,
    encounter_class: nullableString,
    encounter_class_label: nullableString,
    encounter_state: nullableString,
    encounter_state_label: nullableString,
    facility_name: nullableString,
    location: nullableString,
    provider_name: nullableString,
    admitted_from: nullableString,
    discharged_to: nullableString,
    chief_complaint: nullableString,
    assessment: nullableString,
    plan: nullableString,
    diagnoses: z.array(z.object({ code: nullableString, name: nullableString, primary: z.boolean() })),
  }),
  window: z.object({ from: z.string(), to: z.string(), open: z.boolean() }).nullable(),
  care_team: section(z.object({
    name: z.string(),
    role: nullableString,
    role_code: z.string(),
    specialty: nullableString,
    is_primary: z.boolean(),
    period_start: nullableString,
    period_end: nullableString,
  })),
  episodes: section(z.object({
    id: z.number(),
    title: z.string(),
    kind: nullableString,
    status: nullableString,
    started_at: nullableString,
    ended_at: nullableString,
    review_status: PhrReviewStatusSchema,
  })),
  encounters: section(z.object({
    id: z.number(),
    visit_type: nullableString,
    encounter_class: nullableString,
    encounter_class_label: nullableString,
    facility_name: nullableString,
    started_at: nullableString,
    ended_at: nullableString,
    review_status: PhrReviewStatusSchema,
    is_this_visit: z.boolean(),
    episode_ids: z.array(z.number()),
  })),
  medication_changes: section(z.object({
    kind: z.enum(['home', 'new']),
    medication: SummaryMedicationSchema.nullable(),
    steps: z.array(z.object({
      id: z.number(),
      phase: z.enum(['admission', 'discharge']),
      action: z.enum(['continued', 'held', 'changed', 'stopped', 'new']),
      order_medication: SummaryMedicationSchema.nullable(),
      note: nullableString,
      review_status: PhrReviewStatusSchema,
    })),
  })),
  lab_results: section(StaySummaryLabSchema),
  vitals: section(StaySummaryVitalSchema),
  procedures: section(StaySummaryProcedureSchema),
  clinical_notes: section(StaySummaryDocumentSchema).optional(),
  documents: section(StaySummaryDocumentSchema).optional(),
  pending_review_count: z.number().int(),
})

export type StaySummary = z.infer<typeof StaySummarySchema>

export const StaySummaryResponseSchema = z.object({ summary: StaySummarySchema })
