import { z } from 'zod'

import { fetchWrapper } from '@/fetchWrapper'
import { recordReviewDecision, recordReviewDecisions } from '@/phr/clinical/reviewDecision'
import { AiImportResultSchema, decideAiResult } from '@/phr/imports/ai/aiImportsApi'
import { type EhiDecision, ehiFailureText, EhiProposalSchema, reviewEhiProposal } from '@/phr/imports/ehi/ehiApi'
import { proposalView } from '@/phr/imports/ehi/ehiProposalView'
import { isPhrPageId, type PhrPageId } from '@/phr/shell/phrRoutes'

import { reviewStateChanged, ReviewSummarySchema, type ReviewSummaryState } from './reviewSummary'

/**
 * The patient's review queue. Clinical records share a bounded batch review route
 * conditional on the versions listed. Proposals retain the AI import accept and
 * reject routes, and the EHI proposal review route (with its preview digest).
 */
const SectionSchema = z.string().refine(isPhrPageId).transform((value) => value as PhrPageId)

/** One fill as a person compares it with another: the fields that tell two fills apart. */
const FillSummarySchema = z.object({
  id: z.number(),
  filled_on: z.string(),
  name: z.string(),
  strength: z.string().nullable(),
  quantity: z.string().nullable(),
  pharmacy: z.string().nullable(),
  rx_number: z.string().nullable(),
  sources: z.array(z.string()),
  review_status: z.string().optional(),
})
export type FillSummary = z.infer<typeof FillSummarySchema>

const DuplicateSchema = z.object({ fill: FillSummarySchema, candidates: z.array(FillSummarySchema) })
export type FillDuplicate = z.infer<typeof DuplicateSchema>

/** A pharmacy claim on the fill's date that the server would not decide on. */
const EobCandidateSchema = z.object({
  eob_id: z.number(),
  claim_number: z.string().nullable(),
  service_date: z.string().nullable(),
  processed_date: z.string().nullable(),
  total_charges: z.string().nullable(),
  provider_name: z.string().nullable(),
})
export type EobCandidate = z.infer<typeof EobCandidateSchema>

const nullableText = z.string().nullable()

/** What a lab result is judged by, so a person can decide without opening each one. */
const LabFactsSchema = z.object({
  panel: nullableText,
  at: nullableText,
  resulting_lab: nullableText,
  value: nullableText,
  value_numeric: nullableText,
  value_comparator: nullableText,
  unit: nullableText,
  range_min: nullableText,
  range_max: nullableText,
  range_min_inclusive: z.boolean().nullable(),
  range_max_inclusive: z.boolean().nullable(),
  range_unit: nullableText,
  reference_range_text: nullableText,
  abnormal_flag: nullableText,
  /** The same test's measurement before this one, and this one, both in the test's unit. */
  previous: z.object({ at: nullableText, value: z.number(), current: z.number(), unit: nullableText }).nullable(),
})
export type LabFacts = z.infer<typeof LabFactsSchema>

export const RecordItemSchema = z.object({
  type: z.literal('record'),
  key: z.string(),
  id: z.number(),
  section: SectionSchema,
  review_segment: z.string(),
  title: z.string(),
  detail: z.string().nullable(),
  /** Why a person should look closely, such as a fill printed for another name. */
  flags: z.array(z.object({ code: z.string(), message: z.string() })).optional(),
  /** A fill flagged possible_duplicate, beside the existing fills it may repeat. */
  duplicate: DuplicateSchema.optional(),
  /** The pharmacy claims a person may choose from for a fill flagged eob_link_open. */
  eob_candidates: z.array(EobCandidateSchema).optional(),
  /** A fill's own status: a confirmed one is listed only because its claim is unsettled. */
  review_status: z.string().optional(),
  /** Where to open the record when it has no page of its own under its section (an EOB). */
  open_path: z.string().optional(),
  withdrawal_document_ids: z.array(z.number()).optional(),
  /** Only for a lab result. */
  lab: LabFactsSchema.optional(),
  change: z.enum(['new', 'update']),
  version: z.string(),
  updated_at: z.string().nullable(),
})

const AiItemSchema = z.object({
  type: z.literal('ai_result'),
  key: z.string(),
  id: z.number(),
  import_id: z.number(),
  job_type: z.string(),
  result: AiImportResultSchema,
})

const EhiItemSchema = z.object({
  type: z.literal('ehi_proposal'),
  key: z.string(),
  id: z.number(),
  package_id: z.number(),
  section: SectionSchema,
  proposal: EhiProposalSchema,
})

export const ReviewItemSchema = z.discriminatedUnion('type', [RecordItemSchema, AiItemSchema, EhiItemSchema])
export type ReviewItem = z.infer<typeof ReviewItemSchema>

export const ReviewGroupSchema = z.object({
  key: z.string(),
  origin: z.enum(['records', 'ai', 'ehi']),
  label: z.string(),
  name: z.string().nullable(),
  parsed_by_phr: z.boolean(),
  ai_read: z.boolean(),
  execution_mode: z.enum(['api', 'external']).optional(),
  package_id: z.number().optional(),
  document_id: z.number().nullable(),
  date: z.string().nullable(),
  total: z.number(),
  truncated_sections: z.array(z.string()),
  items: z.array(ReviewItemSchema),
})
export type ReviewGroup = z.infer<typeof ReviewGroupSchema>

const QueueSchema = z.object({
  summary: ReviewSummarySchema,
  groups: z.array(ReviewGroupSchema),
  item_limit: z.number(),
  can_manage: z.boolean(),
})

export interface ReviewQueue {
  state: ReviewSummaryState
  groups: ReviewGroup[]
  itemLimit: number
}

export async function getReviewQueue(patientId: number): Promise<ReviewQueue> {
  const parsed = QueueSchema.parse(await fetchWrapper.get(`/api/phr/patients/${patientId}/review`))
  return { state: { summary: parsed.summary, canManage: parsed.can_manage }, groups: parsed.groups, itemLimit: parsed.item_limit }
}

const AI_SECTIONS: Record<string, PhrPageId> = {
  phr_document: 'documents',
  phr_lab_result: 'labs',
  phr_vital: 'vitals',
  phr_medication: 'medications',
  phr_medication_fill: 'medication-fills',
  phr_problem_list: 'conditions',
  phr_procedure: 'procedures',
  phr_immunization: 'immunizations',
  phr_allergy: 'allergies',
  phr_office_visit: 'office-visits',
}

export function sectionOf(item: ReviewItem): PhrPageId {
  return item.type === 'ai_result' ? AI_SECTIONS[item.job_type] ?? 'documents' : item.section
}

/** What approving an EHI proposal means, by its kind: the decision its own review leads with. */
const EHI_APPROVAL: Record<string, EhiDecision> = {
  create: 'accept',
  possible_duplicate: 'accept',
  corroborate: 'accept',
  update: 'approve_update',
  retain: 'retain_evidence',
}

export type ReviewDecision = 'approve' | 'reject'

/** Record one decision through the item's own route. Throws the route's refusal. */
export async function decideReviewItem(patientId: number, item: ReviewItem, decision: ReviewDecision): Promise<void> {
  switch (item.type) {
    case 'record':
      await recordReviewDecision(`/api/phr/patients/${patientId}/${item.review_segment}/${item.id}`, decision === 'approve' ? 'confirmed' : 'rejected', item.version)
      return
    case 'ai_result':
      await decideAiResult(patientId, item.import_id, item.id, decision === 'approve' ? 'accept' : 'reject')
      return
    case 'ehi_proposal':
      // The same rule as its own review screen: never approve a change nobody can see.
      if (decision === 'approve' && item.proposal.kind === 'update' && proposalView(item.proposal).changes.length === 0) {
        throw new Error('This update shows no difference, so there is nothing to approve. Open the import to keep it as evidence or reject it.')
      }
      await reviewEhiProposal(patientId, item.proposal, decision === 'approve' ? EHI_APPROVAL[item.proposal.kind] ?? 'accept' : 'reject')
  }
}

export interface BatchOutcome {
  done: string[]
  failed: Record<string, string>
}

const RejectedSchema = z.object({ items: z.array(RecordItemSchema), can_manage: z.boolean() })
export type RejectedMedications = z.infer<typeof RejectedSchema>

/** Rejected medications and fills, which their own lists leave out. */
export async function getRejectedMedications(patientId: number): Promise<RejectedMedications> {
  return RejectedSchema.parse(await fetchWrapper.get(`/api/phr/patients/${patientId}/review/rejected`))
}

export async function decideReviewItems(patientId: number, items: ReviewItem[], decision: ReviewDecision): Promise<BatchOutcome> {
  const outcome: BatchOutcome = { done: [], failed: {} }
  const records = items.filter((item) => item.type === 'record')
  const batchRecords = records.length > 1
  // Keep the server's bounded request size even when several sections were selected.
  for (let offset = 0; batchRecords && offset < records.length; offset += 100) {
    const chunk = records.slice(offset, offset + 100)
    try {
      const result = await recordReviewDecisions(patientId, chunk.map((item) => ({ segment: item.review_segment, id: item.id, version: item.version })), decision === 'approve' ? 'confirmed' : 'rejected')
      const completed = new Set(result.done.map((item) => `${item.segment}:${item.id}`))
      const failed = new Map(result.failed.map((item) => [`${item.segment}:${item.id}`, item.error]))
      for (const item of chunk) {
        const identity = `${item.review_segment}:${item.id}`
        if (completed.has(identity)) outcome.done.push(item.key)
        else outcome.failed[item.key] = failed.get(identity) ?? 'This record was not reviewed. Reload and try again.'
      }
    } catch (caught) {
      for (const item of chunk) outcome.failed[item.key] = ehiFailureText(caught)
    }
  }
  for (const item of items) {
    if (item.type === 'record' && batchRecords) continue
    try {
      await decideReviewItem(patientId, item, decision)
      outcome.done.push(item.key)
    } catch (caught) {
      outcome.failed[item.key] = ehiFailureText(caught)
    }
  }
  return outcome
}

export type DuplicateAction = 'same' | 'different'

/**
 * Answer a fill's possible-duplicate flag: `same` merges it into the existing fill (and
 * retracts it), `different` clears the flag. Conditional on the version listed (a 409
 * otherwise). Throws the route's refusal.
 */
export async function resolveFillDuplicate(patientId: number, fillId: number, action: DuplicateAction, version: string, candidateFillId?: number): Promise<void> {
  try {
    await fetchWrapper.post(`/api/phr/patients/${patientId}/medication-fills/${fillId}/resolve-duplicate`, {
      action,
      version,
      ...(candidateFillId !== undefined ? { candidate_fill_id: candidateFillId } : {}),
    })
  } finally {
    void reviewStateChanged(patientId)
  }
}

export type EobLinkAnswer = { action: 'link' | 'reject', eobId: number } | { action: 'none' | 'reset' }

/**
 * Answer about a fill's claim: this claim, none of them, not the automatic one, or start over. Evidence only, so it does not touch
 * the fill's review. Throws the route's refusal, such as a claim no longer on offer (409).
 */
export async function answerFillEobLink(patientId: number, fillId: number, answer: EobLinkAnswer): Promise<void> {
  try {
    await fetchWrapper.post(`/api/phr/patients/${patientId}/medication-fills/${fillId}/eob-link`, 'eobId' in answer ? { action: answer.action, eob_id: answer.eobId } : { action: answer.action })
  } finally {
    void reviewStateChanged(patientId)
  }
}
