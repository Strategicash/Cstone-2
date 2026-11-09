double? _asDouble(dynamic value) {
  if (value == null) return null;
  if (value is num) return value.toDouble();
  final text = value.toString().trim();
  if (text.isEmpty) return null;
  return double.tryParse(text);
}

int? _asInt(dynamic value) {
  if (value == null) return null;
  if (value is int) return value;
  if (value is num) return value.round();
  return int.tryParse(value.toString().trim());
}

bool _asBool(dynamic value) {
  if (value == null) return false;
  if (value is bool) return value;
  if (value is num) return value != 0;
  final text = value.toString().trim().toLowerCase();
  return text == '1' || text == 'true' || text == 'yes';
}

String _asString(dynamic value, [String fallback = '']) {
  final text = value?.toString().trim() ?? '';
  return text.isEmpty ? fallback : text;
}

DateTime? _asDate(dynamic value) {
  final text = value?.toString().trim() ?? '';
  if (text.isEmpty) return null;
  return DateTime.tryParse(text.replaceFirst(' ', 'T'));
}

Map<String, dynamic> _asMap(dynamic value) {
  if (value is Map<String, dynamic>) return value;
  if (value is Map) return value.map((k, v) => MapEntry(k.toString(), v));
  return const {};
}

class NutritionTargets {
  const NutritionTargets({
    this.calories,
    this.proteinG,
    this.carbsG,
    this.fatsG,
  });

  final double? calories;
  final double? proteinG;
  final double? carbsG;
  final double? fatsG;

  bool get hasValues =>
      calories != null || proteinG != null || carbsG != null || fatsG != null;

  factory NutritionTargets.fromJson(Map<String, dynamic>? json) {
    final map = json ?? const <String, dynamic>{};
    return NutritionTargets(
      calories: _asDouble(map['daily_calories'] ?? map['calories']),
      proteinG: _asDouble(map['protein_g']),
      carbsG: _asDouble(map['carbs_g']),
      fatsG: _asDouble(map['fats_g']),
    );
  }
}

class MacroTotals {
  const MacroTotals({
    this.calories = 0,
    this.proteinG = 0,
    this.carbsG = 0,
    this.fatsG = 0,
  });

  final double calories;
  final double proteinG;
  final double carbsG;
  final double fatsG;

  static const zero = MacroTotals();

  factory MacroTotals.fromJson(Map<String, dynamic>? json) {
    final map = json ?? const <String, dynamic>{};
    return MacroTotals(
      calories: _asDouble(map['calories']) ?? 0,
      proteinG: _asDouble(map['protein_g']) ?? 0,
      carbsG: _asDouble(map['carbs_g']) ?? 0,
      fatsG: _asDouble(map['fats_g']) ?? 0,
    );
  }
}

class NutritionPlan {
  const NutritionPlan({
    required this.id,
    required this.planName,
    required this.goal,
    this.goalWeightKg,
    this.dailyCalories,
    this.proteinG,
    this.carbsG,
    this.fatsG,
    this.mealsPerDay = 3,
    this.notes = '',
    this.activityLevel = 'moderate',
    this.autoAdjust = true,
    this.isActive = true,
    this.createdAt,
    this.updatedAt,
    this.lastAdjustedAt,
    this.adjustmentNote,
  });

  final int id;
  final String planName;
  final String goal;
  final double? goalWeightKg;
  final double? dailyCalories;
  final double? proteinG;
  final double? carbsG;
  final double? fatsG;
  final int mealsPerDay;
  final String notes;
  final String activityLevel;
  final bool autoAdjust;
  final bool isActive;
  final DateTime? createdAt;
  final DateTime? updatedAt;
  final DateTime? lastAdjustedAt;
  final String? adjustmentNote;

  DateTime? get lastUpdatedAt => updatedAt ?? createdAt;

  double get macroCalories =>
      (proteinG ?? 0) * 4 + (carbsG ?? 0) * 4 + (fatsG ?? 0) * 9;

  NutritionTargets get targets => NutritionTargets(
    calories: dailyCalories,
    proteinG: proteinG,
    carbsG: carbsG,
    fatsG: fatsG,
  );

  String get activityLabel => switch (activityLevel) {
    'sedentary' => 'Sedentary',
    'light' => 'Lightly active',
    'active' => 'Active',
    'very_active' => 'Very active',
    _ => 'Moderately active',
  };

  factory NutritionPlan.fromJson(Map<String, dynamic> json) {
    return NutritionPlan(
      id: _asInt(json['id']) ?? 0,
      planName: _asString(json['plan_name'], 'My Nutrition Plan'),
      goal: _asString(json['goal'], 'Maintenance'),
      goalWeightKg: _asDouble(json['goal_weight_kg']),
      dailyCalories: _asDouble(json['daily_calories'] ?? json['calories']),
      proteinG: _asDouble(json['protein_g']),
      carbsG: _asDouble(json['carbs_g']),
      fatsG: _asDouble(json['fats_g']),
      mealsPerDay: _asInt(json['meals_per_day']) ?? 3,
      notes: _asString(json['notes']),
      activityLevel: _asString(json['activity_level'], 'moderate'),
      autoAdjust: _asBool(json['auto_adjust'] ?? true),
      isActive: _asBool(json['is_active'] ?? true),
      createdAt: _asDate(json['created_at']),
      updatedAt: _asDate(json['updated_at']),
      lastAdjustedAt: _asDate(json['last_adjusted_at']),
      adjustmentNote: _asString(json['adjustment_note']).isEmpty
          ? null
          : _asString(json['adjustment_note']),
    );
  }
}

class NutritionRecommendation {
  const NutritionRecommendation({
    this.status = 'insufficient_data',
    this.eligible = false,
    this.message = '',
    this.current = const NutritionTargets(),
    this.suggested = const NutritionTargets(),
    this.deltaCalories = 0,
    this.trendKgPerWeek,
    this.targetKgPerWeek = 0,
    this.latestWeightKg,
    this.goalWeightKg,
    this.weighInCount = 0,
    this.daysSinceWeighIn,
    this.weeksToGoal,
    this.lastAdjustedAt,
  });

  final String status;
  final bool eligible;
  final String message;
  final NutritionTargets current;
  final NutritionTargets suggested;
  final int deltaCalories;
  final double? trendKgPerWeek;
  final double targetKgPerWeek;
  final double? latestWeightKg;
  final double? goalWeightKg;
  final int weighInCount;
  final int? daysSinceWeighIn;
  final double? weeksToGoal;
  final DateTime? lastAdjustedAt;

  bool get hasSuggestion => suggested.hasValues;

  String get headline => switch (status) {
    'ready' => eligible ? 'Smart adjustment ready' : 'You are on track',
    'applied' => 'Targets updated',
    'no_plan' => 'Set up your plan',
    'disabled' => 'Smart adjustments off',
    'cooldown' => 'Adjustment cooldown',
    'insufficient_data' => 'More weigh-ins needed',
    'at_goal' => 'Goal reached',
    _ => 'Smart insights',
  };

  factory NutritionRecommendation.fromJson(Map<String, dynamic>? json) {
    final map = json ?? const <String, dynamic>{};
    return NutritionRecommendation(
      status: _asString(map['status'], 'insufficient_data'),
      eligible: _asBool(map['eligible']),
      message: _asString(map['message']),
      current: NutritionTargets.fromJson(_asMap(map['current'])),
      suggested: NutritionTargets.fromJson(_asMap(map['suggested'])),
      deltaCalories: _asInt(map['delta_calories']) ?? 0,
      trendKgPerWeek: _asDouble(map['trend_kg_per_week']),
      targetKgPerWeek: _asDouble(map['target_kg_per_week']) ?? 0,
      latestWeightKg: _asDouble(map['latest_weight_kg']),
      goalWeightKg: _asDouble(map['goal_weight_kg']),
      weighInCount: _asInt(map['weigh_in_count']) ?? 0,
      daysSinceWeighIn: _asInt(map['days_since_weigh_in']),
      weeksToGoal: _asDouble(map['weeks_to_goal']),
      lastAdjustedAt: _asDate(map['last_adjusted_at']),
    );
  }
}

class WeightEntry {
  const WeightEntry({
    required this.weightKg,
    required this.recordedAt,
    this.heightCm,
    this.bmi,
  });

  final double weightKg;
  final DateTime? recordedAt;
  final double? heightCm;
  final double? bmi;

  factory WeightEntry.fromJson(Map<String, dynamic> json) {
    return WeightEntry(
      weightKg: _asDouble(json['weight_kg']) ?? 0,
      recordedAt: _asDate(json['recorded_at']),
      heightCm: _asDouble(json['height_cm']),
      bmi: _asDouble(json['bmi']),
    );
  }
}

class FoodLogEntry {
  const FoodLogEntry({
    required this.id,
    required this.foodName,
    this.brand = '',
    this.barcode = '',
    this.mealType = 'snack',
    this.servingGrams,
    this.servings = 1,
    this.calories = 0,
    this.proteinG = 0,
    this.carbsG = 0,
    this.fatsG = 0,
    this.imageUrl = '',
    this.loggedAt,
    this.planId,
  });

  final int id;
  final String foodName;
  final String brand;
  final String barcode;
  final String mealType;
  final double? servingGrams;
  final double servings;
  final double calories;
  final double proteinG;
  final double carbsG;
  final double fatsG;
  final String imageUrl;
  final DateTime? loggedAt;
  final int? planId;

  String get title => brand.isEmpty ? foodName : '$foodName · $brand';

  String get portionLabel {
    if (servingGrams != null && servingGrams! > 0) {
      final grams = servingGrams!.toStringAsFixed(
        servingGrams! % 1 == 0 ? 0 : 1,
      );
      return '$grams g · ${servings.toStringAsFixed(servings % 1 == 0 ? 0 : 1)}×';
    }
    if (servings != 1) {
      return '${servings.toStringAsFixed(servings % 1 == 0 ? 0 : 1)}× serving';
    }
    return '1 serving';
  }

  factory FoodLogEntry.fromJson(Map<String, dynamic> json) {
    return FoodLogEntry(
      id: _asInt(json['id']) ?? 0,
      foodName: _asString(json['food_name'], 'Food'),
      brand: _asString(json['brand']),
      barcode: _asString(json['barcode']),
      mealType: _asString(json['meal_type'], 'snack'),
      servingGrams: _asDouble(json['serving_grams']),
      servings: _asDouble(json['servings']) ?? 1,
      calories: _asDouble(json['calories']) ?? 0,
      proteinG: _asDouble(json['protein_g']) ?? 0,
      carbsG: _asDouble(json['carbs_g']) ?? 0,
      fatsG: _asDouble(json['fats_g']) ?? 0,
      imageUrl: _asString(json['image_url']),
      loggedAt: _asDate(json['logged_at']),
      planId: _asInt(json['plan_id']),
    );
  }
}

class DailyFoodLog {
  const DailyFoodLog({
    required this.date,
    this.totals = MacroTotals.zero,
    this.entries = const [],
  });

  final String date;
  final MacroTotals totals;
  final List<FoodLogEntry> entries;

  factory DailyFoodLog.fromJson(Map<String, dynamic>? json) {
    final map = json ?? const <String, dynamic>{};
    final rawEntries = map['entries'];
    return DailyFoodLog(
      date: _asString(map['date']),
      totals: MacroTotals.fromJson(_asMap(map['totals'])),
      entries: rawEntries is List
          ? rawEntries
                .whereType<Map>()
                .map((e) => FoodLogEntry.fromJson(_asMap(e)))
                .toList()
          : const [],
    );
  }
}

class NutritionDashboard {
  const NutritionDashboard({
    this.plan,
    this.selectedPlanId,
    this.plans = const [],
    this.recommendation = const NutritionRecommendation(),
    this.weightHistory = const [],
    this.foodLog = const DailyFoodLog(date: ''),
    this.serverDate = '',
  });

  final NutritionPlan? plan;
  final int? selectedPlanId;
  final List<NutritionPlan> plans;
  final NutritionRecommendation recommendation;
  final List<WeightEntry> weightHistory;
  final DailyFoodLog foodLog;
  final String serverDate;

  factory NutritionDashboard.fromJson(Map<String, dynamic> json) {
    final rawPlan = json['plan'];
    final rawPlans = json['plans'];
    final rawWeights = json['weight_history'];
    return NutritionDashboard(
      plan: rawPlan is Map ? NutritionPlan.fromJson(_asMap(rawPlan)) : null,
      selectedPlanId: _asInt(json['selected_plan_id']),
      plans: rawPlans is List
          ? rawPlans
                .whereType<Map>()
                .map((e) => NutritionPlan.fromJson(_asMap(e)))
                .toList()
          : const [],
      recommendation: NutritionRecommendation.fromJson(
        _asMap(json['recommendation']),
      ),
      weightHistory: rawWeights is List
          ? rawWeights
                .whereType<Map>()
                .map((e) => WeightEntry.fromJson(_asMap(e)))
                .where((e) => e.weightKg > 0)
                .toList()
          : const [],
      foodLog: DailyFoodLog.fromJson(_asMap(json['food_log'])),
      serverDate: _asString(json['server_date']),
    );
  }
}

class BarcodeProduct {
  const BarcodeProduct({
    required this.barcode,
    required this.name,
    this.brand = '',
    this.imageUrl = '',
    this.servingSize = '',
    this.servingGrams,
    this.per100g = MacroTotals.zero,
    this.source = '',
  });

  final String barcode;
  final String name;
  final String brand;
  final String imageUrl;
  final String servingSize;
  final double? servingGrams;
  final MacroTotals per100g;
  final String source;

  String get title => brand.isEmpty ? name : '$name · $brand';

  factory BarcodeProduct.fromJson(Map<String, dynamic> json) {
    return BarcodeProduct(
      barcode: _asString(json['barcode']),
      name: _asString(json['name'], 'Unknown product'),
      brand: _asString(json['brand']),
      imageUrl: _asString(json['image_url']),
      servingSize: _asString(json['serving_size']),
      servingGrams: _asDouble(json['serving_grams']),
      per100g: MacroTotals.fromJson(_asMap(json['per_100g'])),
      source: _asString(json['source']),
    );
  }
}

String mealTypeLabel(String mealType) {
  return switch (mealType) {
    'breakfast' => 'Breakfast',
    'lunch' => 'Lunch',
    'dinner' => 'Dinner',
    _ => 'Snack',
  };
}

const mealTypeOptions = ['breakfast', 'lunch', 'dinner', 'snack'];
