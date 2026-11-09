import 'package:flutter/material.dart';

import '../config/nutrition_api.dart';
import '../models/nutrition_models.dart';
import '../theme/app_theme.dart';

Future<void> showLogNutritionPlanSheet(
  BuildContext context, {
  required int memberId,
  NutritionPlan? plan,
  NutritionRecommendation? recommendation,
  VoidCallback? onSaved,
}) {
  return showModalBottomSheet<void>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    backgroundColor: Theme.of(context).colorScheme.surface,
    shape: const RoundedRectangleBorder(
      borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
    ),
    builder: (_) => _PlanFormSheet(
      memberId: memberId,
      plan: plan,
      recommendation: recommendation,
      onSaved: onSaved,
    ),
  );
}

class _PlanFormSheet extends StatefulWidget {
  const _PlanFormSheet({
    required this.memberId,
    this.plan,
    this.recommendation,
    this.onSaved,
  });

  final int memberId;
  final NutritionPlan? plan;
  final NutritionRecommendation? recommendation;
  final VoidCallback? onSaved;

  @override
  State<_PlanFormSheet> createState() => _PlanFormSheetState();
}

class _PlanFormSheetState extends State<_PlanFormSheet> {
  static const _goals = [
    'Weight Loss',
    'Muscle Gain',
    'Maintenance',
    'Body Recomposition',
  ];

  static const _activityOptions = {
    'sedentary': 'Sedentary',
    'light': 'Lightly active',
    'moderate': 'Moderately active',
    'active': 'Active',
    'very_active': 'Very active',
  };

  late final TextEditingController _planName;
  late final TextEditingController _goalWeight;
  late final TextEditingController _calories;
  late final TextEditingController _protein;
  late final TextEditingController _carbs;
  late final TextEditingController _fats;
  late final TextEditingController _mealsPerDay;
  late final TextEditingController _notes;

  late String _goal;
  late String _activity;
  late bool _autoAdjust;
  bool _isSaving = false;
  String? _error;

  bool get _isEditing => widget.plan != null;

  @override
  void initState() {
    super.initState();
    final plan = widget.plan;
    _planName = TextEditingController(
      text: plan?.planName ?? 'My Nutrition Plan',
    );
    _goalWeight = TextEditingController(text: _numberText(plan?.goalWeightKg));
    _calories = TextEditingController(
      text: plan?.dailyCalories == null
          ? ''
          : plan!.dailyCalories!.round().toString(),
    );
    _protein = TextEditingController(text: _numberText(plan?.proteinG));
    _carbs = TextEditingController(text: _numberText(plan?.carbsG));
    _fats = TextEditingController(text: _numberText(plan?.fatsG));
    _mealsPerDay = TextEditingController(
      text: (plan?.mealsPerDay ?? 3).toString(),
    );
    _notes = TextEditingController(text: plan?.notes ?? '');
    _goal = _normalizeGoal(plan?.goal);
    _activity = _activityOptions.containsKey(plan?.activityLevel)
        ? plan!.activityLevel
        : 'moderate';
    _autoAdjust = plan?.autoAdjust ?? true;
  }

  @override
  void dispose() {
    _planName.dispose();
    _goalWeight.dispose();
    _calories.dispose();
    _protein.dispose();
    _carbs.dispose();
    _fats.dispose();
    _mealsPerDay.dispose();
    _notes.dispose();
    super.dispose();
  }

  static String _normalizeGoal(String? raw) {
    final value = raw?.trim() ?? '';
    if (_goals.contains(value)) return value;
    final lower = value.toLowerCase();
    if (lower.contains('lose') || lower == 'cut') return 'Weight Loss';
    if (lower.contains('muscle') || lower.contains('bulk')) {
      return 'Muscle Gain';
    }
    if (lower.contains('recomp')) return 'Body Recomposition';
    return 'Maintenance';
  }

  static String _numberText(double? value) {
    if (value == null) return '';
    return value % 1 == 0 ? value.toStringAsFixed(0) : value.toStringAsFixed(1);
  }

  int get _macroCalories {
    final protein = double.tryParse(_protein.text) ?? 0;
    final carbs = double.tryParse(_carbs.text) ?? 0;
    final fats = double.tryParse(_fats.text) ?? 0;
    return (protein * 4 + carbs * 4 + fats * 9).round();
  }

  void _applySuggestion() {
    final suggested = widget.recommendation?.suggested;
    if (suggested == null) return;
    setState(() {
      if (suggested.calories != null) {
        _calories.text = suggested.calories!.round().toString();
      }
      if (suggested.proteinG != null) {
        _protein.text = suggested.proteinG!.round().toString();
      }
      if (suggested.carbsG != null) {
        _carbs.text = suggested.carbsG!.round().toString();
      }
      if (suggested.fatsG != null) {
        _fats.text = suggested.fatsG!.round().toString();
      }
    });
  }

  Future<void> _save() async {
    final planName = _planName.text.trim();
    if (planName.isEmpty) {
      setState(() => _error = 'Plan name is required.');
      return;
    }
    if (_calories.text.trim().isNotEmpty &&
        double.tryParse(_calories.text.trim()) == null) {
      setState(() => _error = 'Daily calories must be a number.');
      return;
    }

    setState(() {
      _isSaving = true;
      _error = null;
    });

    try {
      await NutritionApi.savePlan(
        memberId: widget.memberId,
        planId: widget.plan?.id,
        planName: planName,
        goal: _goal,
        goalWeightKg: double.tryParse(_goalWeight.text.trim()),
        dailyCalories: double.tryParse(_calories.text.trim()),
        proteinG: double.tryParse(_protein.text.trim()),
        carbsG: double.tryParse(_carbs.text.trim()),
        fatsG: double.tryParse(_fats.text.trim()),
        mealsPerDay: int.tryParse(_mealsPerDay.text.trim()) ?? 3,
        notes: _notes.text.trim().isEmpty ? null : _notes.text.trim(),
        activityLevel: _activity,
        autoAdjust: _autoAdjust,
      );

      if (!mounted) return;
      final messenger = ScaffoldMessenger.of(context);
      Navigator.of(context).pop();
      widget.onSaved?.call();
      messenger
        ..hideCurrentSnackBar()
        ..showSnackBar(
          SnackBar(content: Text(_isEditing ? 'Plan updated' : 'Plan created')),
        );
    } on NutritionApiException catch (e) {
      if (!mounted) return;
      setState(() {
        _isSaving = false;
        _error = e.message;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() {
        _isSaving = false;
        _error = 'Could not connect to server';
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final recommendedTargets = widget.recommendation?.suggested;
    final suggested =
        recommendedTargets != null &&
            recommendedTargets.hasValues &&
            recommendedTargets.calories != null
        ? recommendedTargets
        : null;
    final macroCalories = _macroCalories;
    final targetCalories = int.tryParse(_calories.text.trim());
    final diff = targetCalories == null ? null : macroCalories - targetCalories;
    final mealOptions = <int>{
      2,
      3,
      4,
      5,
      6,
      widget.plan?.mealsPerDay ?? 3,
    }.toList()..sort();

    return Padding(
      padding: EdgeInsets.only(
        bottom: MediaQuery.of(context).viewInsets.bottom,
      ),
      child: SingleChildScrollView(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(20, 10, 20, 24),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Center(
                child: Container(
                  width: 42,
                  height: 4,
                  decoration: BoxDecoration(
                    color: theme.colorScheme.outlineVariant,
                    borderRadius: BorderRadius.circular(4),
                  ),
                ),
              ),
              const SizedBox(height: 16),
              Row(
                children: [
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          _isEditing
                              ? 'Edit nutrition plan'
                              : 'New nutrition plan',
                          style: theme.textTheme.headlineSmall?.copyWith(
                            fontWeight: FontWeight.bold,
                          ),
                        ),
                        const SizedBox(height: 4),
                        Text(
                          _isEditing
                              ? 'Update targets, activity level, or smart adjustment settings.'
                              : 'Create a plan with calorie and macro targets.',
                          style: theme.textTheme.bodySmall?.copyWith(
                            color: theme.colorScheme.onSurfaceVariant,
                          ),
                        ),
                      ],
                    ),
                  ),
                  IconButton(
                    onPressed: () => Navigator.of(context).pop(),
                    tooltip: 'Close',
                    icon: const Icon(Icons.close),
                  ),
                ],
              ),
              const SizedBox(height: 18),

              _FormSection(
                icon: Icons.description_outlined,
                title: 'Plan basics',
                children: [
                  TextField(
                    controller: _planName,
                    textCapitalization: TextCapitalization.words,
                    decoration: _decoration(
                      context,
                      label: 'Plan name',
                      hint: 'e.g. Cutting phase — week 1',
                    ),
                  ),
                  const SizedBox(height: 12),
                  DropdownButtonFormField<String>(
                    initialValue: _goal,
                    decoration: _decoration(context, label: 'Goal'),
                    items: _goals
                        .map(
                          (goal) =>
                              DropdownMenuItem(value: goal, child: Text(goal)),
                        )
                        .toList(),
                    onChanged: (value) {
                      if (value != null) setState(() => _goal = value);
                    },
                  ),
                  const SizedBox(height: 12),
                  Row(
                    children: [
                      Expanded(
                        child: TextField(
                          controller: _goalWeight,
                          keyboardType: const TextInputType.numberWithOptions(
                            decimal: true,
                          ),
                          decoration: _decoration(
                            context,
                            label: 'Goal weight',
                            hint: '70',
                            suffix: 'kg',
                          ),
                        ),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: DropdownButtonFormField<String>(
                          initialValue: _activity,
                          decoration: _decoration(
                            context,
                            label: 'Activity level',
                          ),
                          items: _activityOptions.entries
                              .map(
                                (entry) => DropdownMenuItem(
                                  value: entry.key,
                                  child: Text(entry.value),
                                ),
                              )
                              .toList(),
                          onChanged: (value) {
                            if (value != null) {
                              setState(() => _activity = value);
                            }
                          },
                        ),
                      ),
                    ],
                  ),
                ],
              ),
              const SizedBox(height: 14),

              _FormSection(
                icon: Icons.auto_awesome,
                title: 'Smart adjustments',
                children: [
                  SwitchListTile.adaptive(
                    contentPadding: EdgeInsets.zero,
                    value: _autoAdjust,
                    onChanged: (value) => setState(() => _autoAdjust = value),
                    title: const Text('Suggest dynamic target updates'),
                    subtitle: Text(
                      'Recalculate calories and macros from your weight trend. You always confirm before changes are applied.',
                      style: theme.textTheme.bodySmall?.copyWith(
                        color: theme.colorScheme.onSurfaceVariant,
                      ),
                    ),
                  ),
                  if (suggested != null) ...[
                    const SizedBox(height: 6),
                    Container(
                      width: double.infinity,
                      padding: const EdgeInsets.all(12),
                      decoration: BoxDecoration(
                        color: AppColors.accent.withValues(alpha: 0.08),
                        borderRadius: BorderRadius.circular(12),
                        border: Border.all(
                          color: AppColors.accent.withValues(alpha: 0.2),
                        ),
                      ),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            'Suggested targets',
                            style: theme.textTheme.labelMedium?.copyWith(
                              fontWeight: FontWeight.bold,
                              color: AppColors.accent,
                            ),
                          ),
                          const SizedBox(height: 4),
                          Text(
                            '${suggested.calories?.round() ?? '—'} kcal · '
                            'P ${suggested.proteinG?.round() ?? '—'}g · '
                            'C ${suggested.carbsG?.round() ?? '—'}g · '
                            'F ${suggested.fatsG?.round() ?? '—'}g',
                            style: theme.textTheme.bodySmall,
                          ),
                          const SizedBox(height: 6),
                          TextButton.icon(
                            onPressed: _applySuggestion,
                            icon: const Icon(Icons.auto_fix_high, size: 16),
                            label: const Text('Use suggested targets'),
                          ),
                        ],
                      ),
                    ),
                  ],
                ],
              ),
              const SizedBox(height: 14),

              _FormSection(
                icon: Icons.local_fire_department_outlined,
                title: 'Daily targets',
                children: [
                  TextField(
                    controller: _calories,
                    keyboardType: TextInputType.number,
                    onChanged: (_) => setState(() {}),
                    decoration: _decoration(
                      context,
                      label: 'Daily calories',
                      hint: '2000',
                      suffix: 'kcal',
                    ),
                  ),
                  const SizedBox(height: 12),
                  Row(
                    children: [
                      Expanded(
                        child: TextField(
                          controller: _protein,
                          keyboardType: const TextInputType.numberWithOptions(
                            decimal: true,
                          ),
                          onChanged: (_) => setState(() {}),
                          decoration: _decoration(
                            context,
                            label: 'Protein',
                            suffix: 'g',
                          ),
                        ),
                      ),
                      const SizedBox(width: 10),
                      Expanded(
                        child: TextField(
                          controller: _carbs,
                          keyboardType: const TextInputType.numberWithOptions(
                            decimal: true,
                          ),
                          onChanged: (_) => setState(() {}),
                          decoration: _decoration(
                            context,
                            label: 'Carbs',
                            suffix: 'g',
                          ),
                        ),
                      ),
                      const SizedBox(width: 10),
                      Expanded(
                        child: TextField(
                          controller: _fats,
                          keyboardType: const TextInputType.numberWithOptions(
                            decimal: true,
                          ),
                          onChanged: (_) => setState(() {}),
                          decoration: _decoration(
                            context,
                            label: 'Fats',
                            suffix: 'g',
                          ),
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 10),
                  Row(
                    children: [
                      Icon(
                        Icons.calculate_outlined,
                        size: 16,
                        color: theme.colorScheme.onSurfaceVariant,
                      ),
                      const SizedBox(width: 6),
                      Expanded(
                        child: Text(
                          'Macros total $macroCalories kcal',
                          style: theme.textTheme.labelSmall?.copyWith(
                            color: theme.colorScheme.onSurfaceVariant,
                            fontWeight: FontWeight.w600,
                          ),
                        ),
                      ),
                      if (diff != null)
                        Text(
                          diff == 0
                              ? 'Matches target'
                              : '${diff > 0 ? '+' : ''}$diff vs target',
                          style: theme.textTheme.labelSmall?.copyWith(
                            fontWeight: FontWeight.w700,
                            color: diff == 0
                                ? _goalColor
                                : (diff > 0 ? Colors.orange : Colors.blueGrey),
                          ),
                        ),
                    ],
                  ),
                ],
              ),
              const SizedBox(height: 14),

              _FormSection(
                icon: Icons.schedule,
                title: 'Schedule & notes',
                children: [
                  Row(
                    children: [
                      Expanded(
                        child: DropdownButtonFormField<int>(
                          initialValue:
                              mealOptions.contains(
                                int.tryParse(_mealsPerDay.text),
                              )
                              ? int.tryParse(_mealsPerDay.text)
                              : (widget.plan?.mealsPerDay ?? 3),
                          decoration: _decoration(
                            context,
                            label: 'Meals per day',
                          ),
                          items: mealOptions
                              .map(
                                (meals) => DropdownMenuItem(
                                  value: meals,
                                  child: Text('$meals meals'),
                                ),
                              )
                              .toList(),
                          onChanged: (value) {
                            if (value != null) {
                              setState(() {
                                _mealsPerDay.text = value.toString();
                              });
                            }
                          },
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 12),
                  TextField(
                    controller: _notes,
                    minLines: 3,
                    maxLines: 5,
                    textCapitalization: TextCapitalization.sentences,
                    decoration: _decoration(
                      context,
                      label: 'Notes or meal guide',
                      hint: 'Meal timing, foods to prioritize, coach notes…',
                    ),
                  ),
                ],
              ),
              if (_error != null) ...[
                const SizedBox(height: 14),
                Text(
                  _error!,
                  style: const TextStyle(color: Colors.red, fontSize: 13),
                  textAlign: TextAlign.center,
                ),
              ],
              const SizedBox(height: 18),
              FilledButton.icon(
                onPressed: _isSaving ? null : _save,
                style: FilledButton.styleFrom(
                  backgroundColor: AppColors.accent,
                  foregroundColor: Colors.white,
                  padding: const EdgeInsets.symmetric(vertical: 15),
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(14),
                  ),
                ),
                icon: _isSaving
                    ? const SizedBox(
                        width: 18,
                        height: 18,
                        child: CircularProgressIndicator(
                          strokeWidth: 2,
                          color: Colors.white,
                        ),
                      )
                    : const Icon(Icons.save_outlined),
                label: Text(
                  _isSaving
                      ? 'Saving…'
                      : (_isEditing ? 'Save changes' : 'Create plan'),
                  style: const TextStyle(fontWeight: FontWeight.bold),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _FormSection extends StatelessWidget {
  const _FormSection({
    required this.icon,
    required this.title,
    required this.children,
  });

  final IconData icon;
  final String title;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: theme.colorScheme.surfaceContainerHighest.withValues(alpha: 0.4),
        borderRadius: BorderRadius.circular(16),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Icon(icon, size: 18, color: AppColors.accent),
              const SizedBox(width: 7),
              Text(
                title,
                style: theme.textTheme.titleSmall?.copyWith(
                  fontWeight: FontWeight.bold,
                ),
              ),
            ],
          ),
          const SizedBox(height: 12),
          ...children,
        ],
      ),
    );
  }
}

InputDecoration _decoration(
  BuildContext context, {
  required String label,
  String? hint,
  String? suffix,
}) {
  final theme = Theme.of(context);
  return InputDecoration(
    labelText: label,
    hintText: hint,
    suffixText: suffix,
    isDense: true,
    filled: true,
    fillColor: theme.colorScheme.surface,
    contentPadding: const EdgeInsets.symmetric(horizontal: 12, vertical: 14),
    border: OutlineInputBorder(
      borderRadius: BorderRadius.circular(12),
      borderSide: BorderSide(color: theme.dividerColor),
    ),
    enabledBorder: OutlineInputBorder(
      borderRadius: BorderRadius.circular(12),
      borderSide: BorderSide(color: theme.dividerColor),
    ),
    focusedBorder: OutlineInputBorder(
      borderRadius: BorderRadius.circular(12),
      borderSide: const BorderSide(color: AppColors.accent, width: 1.4),
    ),
  );
}

const _goalColor = Color(0xFF43A047);
