import 'dart:convert';

import '../models/nutrition_models.dart';
import 'api_client.dart';

class NutritionApiException implements Exception {
  const NutritionApiException(this.message, {this.notFound = false});

  final String message;
  final bool notFound;

  @override
  String toString() => message;
}

class NutritionApi {
  NutritionApi._();

  static Map<String, dynamic> _decode(String body) {
    final decoded = jsonDecode(body);
    if (decoded is Map<String, dynamic>) return decoded;
    if (decoded is Map) {
      return decoded.map((key, value) => MapEntry(key.toString(), value));
    }
    throw const NutritionApiException('Unexpected server response');
  }

  static void _ensureSuccess(Map<String, dynamic> data) {
    if (data['success'] == true) return;
    throw NutritionApiException(
      data['message']?.toString() ?? 'Request failed',
      notFound: data['not_found'] == true,
    );
  }

  static String _query(Map<String, String> params) {
    return params.entries
        .map((entry) => '${entry.key}=${Uri.encodeQueryComponent(entry.value)}')
        .join('&');
  }

  static String formatDate(DateTime date) {
    final month = date.month.toString().padLeft(2, '0');
    final day = date.day.toString().padLeft(2, '0');
    return '${date.year}-$month-$day';
  }

  static String formatDateTime(DateTime date) {
    final hour = date.hour.toString().padLeft(2, '0');
    final minute = date.minute.toString().padLeft(2, '0');
    final second = date.second.toString().padLeft(2, '0');
    return '${formatDate(date)} $hour:$minute:$second';
  }

  static Future<NutritionDashboard> fetchDashboard({
    required int memberId,
    int? planId,
    DateTime? date,
  }) async {
    final params = <String, String>{
      'member_id': '$memberId',
      if (planId != null && planId > 0) 'plan_id': '$planId',
      if (date != null) 'date': formatDate(date),
    };
    final response = await ApiClient.get(
      'api_get_nutrition_plan.php?${_query(params)}',
    );
    final data = _decode(response.body);
    _ensureSuccess(data);
    return NutritionDashboard.fromJson(data);
  }

  static Future<NutritionPlan> savePlan({
    required int memberId,
    int? planId,
    required String planName,
    required String goal,
    double? goalWeightKg,
    double? dailyCalories,
    double? proteinG,
    double? carbsG,
    double? fatsG,
    int mealsPerDay = 3,
    String? notes,
    String activityLevel = 'moderate',
    bool autoAdjust = true,
  }) async {
    final response = await ApiClient.post('api_save_nutrition_plan.php', {
      'member_id': memberId,
      if (planId != null && planId > 0) 'id': planId,
      'plan_name': planName,
      'goal': goal,
      'goal_weight_kg': goalWeightKg,
      'daily_calories': dailyCalories,
      'protein_g': proteinG,
      'carbs_g': carbsG,
      'fats_g': fatsG,
      'meals_per_day': mealsPerDay,
      'notes': notes,
      'activity_level': activityLevel,
      'auto_adjust': autoAdjust,
    });
    final data = _decode(response.body);
    _ensureSuccess(data);
    final plan = data['plan'];
    if (plan is! Map) {
      throw const NutritionApiException('Saved plan was not returned');
    }
    return NutritionPlan.fromJson(
      plan is Map<String, dynamic>
          ? plan
          : plan.map((key, value) => MapEntry(key.toString(), value)),
    );
  }

  static Future<void> deletePlan({
    required int memberId,
    required int planId,
  }) async {
    final response = await ApiClient.delete('api_delete_nutrition_plan.php', {
      'member_id': memberId,
      'id': planId,
    });
    final data = _decode(response.body);
    _ensureSuccess(data);
  }

  static Future<NutritionPlan> activatePlan({
    required int memberId,
    required int planId,
  }) async {
    final response = await ApiClient.post('api_activate_nutrition_plan.php', {
      'member_id': memberId,
      'plan_id': planId,
    });
    final data = _decode(response.body);
    _ensureSuccess(data);
    final plan = data['plan'];
    if (plan is! Map) {
      throw const NutritionApiException('Activated plan was not returned');
    }
    return NutritionPlan.fromJson(
      plan is Map<String, dynamic>
          ? plan
          : plan.map((key, value) => MapEntry(key.toString(), value)),
    );
  }

  static Future<NutritionPlan> autoAdjust({
    required int memberId,
    required int planId,
  }) async {
    final response = await ApiClient.post(
      'api_auto_adjust_nutrition_plan.php',
      {'member_id': memberId, 'plan_id': planId},
    );
    final data = _decode(response.body);
    _ensureSuccess(data);
    final plan = data['plan'];
    if (plan is! Map) {
      throw const NutritionApiException('Adjusted plan was not returned');
    }
    return NutritionPlan.fromJson(
      plan is Map<String, dynamic>
          ? plan
          : plan.map((key, value) => MapEntry(key.toString(), value)),
    );
  }

  static Future<DailyFoodLog> fetchFoodLog({
    required int memberId,
    DateTime? date,
  }) async {
    final params = <String, String>{
      'user_id': '$memberId',
      if (date != null) 'date': formatDate(date),
    };
    final response = await ApiClient.get(
      'api_get_food_logs.php?${_query(params)}',
    );
    final data = _decode(response.body);
    _ensureSuccess(data);
    final foodLog = data['food_log'];
    return DailyFoodLog.fromJson(
      foodLog is Map
          ? (foodLog is Map<String, dynamic>
                ? foodLog
                : foodLog.map((key, value) => MapEntry(key.toString(), value)))
          : null,
    );
  }

  static Future<FoodLogEntry?> saveFoodLog({
    required int memberId,
    int? entryId,
    int? planId,
    required String foodName,
    String brand = '',
    String barcode = '',
    String mealType = 'snack',
    double? servingGrams,
    double servings = 1,
    double calories = 0,
    double proteinG = 0,
    double carbsG = 0,
    double fatsG = 0,
    String imageUrl = '',
    DateTime? date,
    DateTime? loggedAt,
  }) async {
    final response = await ApiClient.post('api_save_food_log.php', {
      'user_id': memberId,
      if (entryId != null && entryId > 0) 'id': entryId,
      'plan_id': planId,
      'food_name': foodName,
      'brand': brand,
      'barcode': barcode,
      'meal_type': mealType,
      'serving_grams': servingGrams,
      'servings': servings,
      'calories': calories,
      'protein_g': proteinG,
      'carbs_g': carbsG,
      'fats_g': fatsG,
      'image_url': imageUrl,
      if (date != null) 'date': formatDate(date),
      if (loggedAt != null) 'logged_at': formatDateTime(loggedAt),
    });
    final data = _decode(response.body);
    _ensureSuccess(data);
    final entry = data['entry'];
    if (entry is! Map) return null;
    return FoodLogEntry.fromJson(
      entry is Map<String, dynamic>
          ? entry
          : entry.map((key, value) => MapEntry(key.toString(), value)),
    );
  }

  static Future<void> deleteFoodLog({
    required int memberId,
    required int entryId,
  }) async {
    final response = await ApiClient.delete('api_delete_food_log.php', {
      'user_id': memberId,
      'id': entryId,
    });
    final data = _decode(response.body);
    _ensureSuccess(data);
  }

  static Future<BarcodeProduct> lookupBarcode(String barcode) async {
    final response = await ApiClient.get(
      'api_lookup_barcode.php?barcode=${Uri.encodeQueryComponent(barcode)}',
      timeout: const Duration(seconds: 14),
    );
    final data = _decode(response.body);
    _ensureSuccess(data);
    final product = data['product'];
    if (product is! Map) {
      throw const NutritionApiException('Product details were not returned');
    }
    return BarcodeProduct.fromJson(
      product is Map<String, dynamic>
          ? product
          : product.map((key, value) => MapEntry(key.toString(), value)),
    );
  }
}
