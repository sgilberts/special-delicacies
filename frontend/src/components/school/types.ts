export type MealGroup = {
  id: number;
  label: string;
  grade_level: string | null;
  headcount: number | null;
  dietary_summary: string | null;
  is_active: boolean;
};

export type Student = {
  id: number;
  school_reference: string | null;
  display_label: string;
  grade_level: string | null;
  meal_group_id: number | null;
  meal_group: string | null;
  is_active: boolean;
  active_dietary_count: number;
  safety_critical_count: number;
};

export type SchoolRequirement = {
  id: number;
  requirement_type: string;
  description: string;
  instructions: string | null;
  is_active: boolean;
  effective_from: string | null;
};

export type StudentRequirement = {
  id: number;
  student_id: number;
  student_label: string | null;
  restriction_type: string;
  allergen: string | null;
  ingredients_to_avoid: string | null;
  preparation_instructions: string | null;
  packaging_instructions: string | null;
  cross_contact_instructions: string | null;
  severity: string;
  is_safety_critical: boolean;
  notes: string | null;
  is_active: boolean;
};

export type DietaryChangeLogEntry = {
  id: number;
  subject_type: string;
  subject_id: number;
  subject_label: string | null;
  action: string;
  affects_submitted_orders: boolean;
  actor: string | null;
  created_at: string;
};

export type StudentOverview = { meal_groups: MealGroup[]; students: Student[] };

export type DietaryOverview = {
  requirements: SchoolRequirement[];
  student_requirements: StudentRequirement[];
  change_log: DietaryChangeLogEntry[];
};

export type SchoolAbilities = {
  manage_students: boolean;
  manage_dietary: boolean;
};

export const requirementTypeLabels: Record<string, string> = {
  vegetarian: "Vegetarian",
  restriction: "Restriction",
  preference: "Preference",
  preparation: "Preparation",
  packaging: "Packaging",
  labelling: "Labelling",
};

export const restrictionTypeLabels: Record<string, string> = {
  allergy: "Allergy",
  intolerance: "Intolerance",
  preference: "Preference",
  religious: "Religious",
  medical: "Medical",
};

export const allergenLabels: Record<string, string> = {
  peanuts: "Peanuts",
  tree_nuts: "Tree nuts",
  milk: "Milk",
  eggs: "Eggs",
  fish: "Fish",
  shellfish: "Shellfish",
  wheat_gluten: "Wheat / gluten",
  soy: "Soy",
  sesame: "Sesame",
  other: "Other (describe in notes)",
};

export const severityLabels: Record<string, string> = {
  safety_critical: "Safety-critical (allergy warning)",
  advisory: "Advisory (preference)",
};

export const actionLabels: Record<string, string> = {
  created: "Created",
  updated: "Updated",
  deactivated: "Deactivated",
  reactivated: "Reactivated",
};

export const subjectLabels: Record<string, string> = {
  student: "Student",
  group: "Meal group",
  school: "School-wide",
};

export const SAFETY_STATEMENT =
  "These records carry instructions to the kitchen. The system does not certify that any meal is allergy-safe — the kitchen must verify ingredients and preparation.";
