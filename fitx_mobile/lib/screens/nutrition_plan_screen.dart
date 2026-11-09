import 'dart:math' as math;

import 'package:fl_chart/fl_chart.dart';
import 'package:flutter/material.dart';
import 'package:intl/intl.dart';

import '../config/nutrition_api.dart';
import '../models/nutrition_models.dart';
import '../theme/app_theme.dart';
import '../widgets/food_log_sheet.dart';
import '../widgets/log_body_metrics_sheet.dart';
import '../widgets/log_nutrition_plan_sheet.dart';
import 'barcode_scanner_screen.dart';

const _proteinColor = Color(0xFF4CAF50);
const _carbsColor = Color(0xFF2196F3);
const _fatsColor = Color(0xFFFF9800);
const _goalColor = Color(0xFF43A047);

class NutritionPlanScreen extends StatefulWidget {
  const NutritionPlanScreen({super.key, required this.memberId});

  final int memberId;

  @override
  State<NutritionPlanScreen> createState() => _NutritionPlanScreenState();
}

class _NutritionPlanScreenState extends State<NutritionPlanScreen>
    with SingleTickerProviderStateMixin {
  late final TabController _tabController;
  NutritionDashboard? _dashboard;
  bool _isLoading = true;
  bool _isAdjusting = false;
  String? _error;
  late DateTime _selectedDate;
  int _fetchSequence = 0;

  DateTime get _today => DateUtils.dateOnly(DateTime.now());

  @override
  void initState() {
    super.initState();
    _selectedDate = _today;
    _tabController = TabController(length: 3, vsync: this);
    _fetch();
  }

  @override
  void dispose() {
    _tabController.dispose();
    super.dispose();
  }

  Future<void> _fetch({bool showLoading = true}) async {
    final sequence = ++_fetchSequence;
    if (showLoading) {
      setState(() {
        _isLoading = true;
        _error = null;
      });
    }

    try {
      final dashboard = await NutritionApi.fetchDashboard(
        memberId: widget.memberId,
        date: _selectedDate,
      );
      if (!mounted || sequence != _fetchSequence) return;
      setState(() {
        _dashboard = dashboard;
        _isLoading = false;
        _error = null;
      });
    } on NutritionApiException catch (e) {
      if (!mounted || sequence != _fetchSequence) return;
      setState(() {
        _error = e.message;
        _isLoading = false;
      });
    } catch (_) {
      if (!mounted || sequence != _fetchSequence) return;
      setState(() {
        _error = 'Could not connect to server';
        _isLoading = false;
      });
    }
  }

  Future<void> _refreshFoodLog() async {
    await _fetch(showLoading: false);
  }

  void _changeDate(int days) {
    final next = DateUtils.addDaysToDate(_selectedDate, days);
    if (next.isAfter(_today)) return;
    setState(() => _selectedDate = next);
    _fetch(showLoading: false);
  }

  Future<void> _pickDate() async {
    final picked = await showDatePicker(
      context: context,
      initialDate: _selectedDate,
      firstDate: _today.subtract(const Duration(days: 365)),
      lastDate: _today,
      helpText: 'Select food log date',
    );
    if (picked == null || !mounted) return;
    setState(() => _selectedDate = DateUtils.dateOnly(picked));
    _fetch(showLoading: false);
  }

  void _openPlanForm({NutritionPlan? plan}) {
    final activePlan = _dashboard?.plan;
    final showsActiveSuggestion =
        plan == null || (activePlan != null && plan.id == activePlan.id);
    showLogNutritionPlanSheet(
      context,
      memberId: widget.memberId,
      plan: plan,
      recommendation: showsActiveSuggestion ? _dashboard?.recommendation : null,
      onSaved: _refreshFoodLog,
    );
  }

  Future<void> _scanFood() async {
    final barcode = await Navigator.of(context).push<String>(
      MaterialPageRoute(builder: (_) => const BarcodeScannerScreen()),
    );
    if (barcode == null || barcode.isEmpty || !mounted) return;

    await showFoodLogSheet(
      context,
      memberId: widget.memberId,
      planId: _dashboard?.plan?.id,
      date: _selectedDate,
      barcode: barcode,
      initialMealType: _mealTypeForNow(),
      onSaved: _refreshFoodLog,
    );
  }

  Future<void> _openFoodForm({String? mealType, FoodLogEntry? existing}) async {
    await showFoodLogSheet(
      context,
      memberId: widget.memberId,
      planId: existing?.planId ?? _dashboard?.plan?.id,
      date: _selectedDate,
      initialMealType: mealType ?? _mealTypeForNow(),
      existing: existing,
      onSaved: _refreshFoodLog,
    );
  }

  Future<void> _deleteFoodEntry(FoodLogEntry entry) async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Delete food entry?'),
        content: Text('Remove "${entry.title}" from your log?'),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: const Text('Cancel'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(true),
            style: FilledButton.styleFrom(backgroundColor: Colors.red),
            child: const Text('Delete'),
          ),
        ],
      ),
    );
    if (confirmed != true || !mounted) return;

    try {
      await NutritionApi.deleteFoodLog(
        memberId: widget.memberId,
        entryId: entry.id,
      );
      if (!mounted) return;
      _showMessage('Food entry deleted');
      await _fetch(showLoading: false);
    } on NutritionApiException catch (e) {
      if (!mounted) return;
      _showMessage(e.message);
    } catch (_) {
      if (!mounted) return;
      _showMessage('Could not connect to server');
    }
  }

  Future<void> _applySmartAdjustment() async {
    final plan = _dashboard?.plan;
    if (plan == null) return;

    setState(() => _isAdjusting = true);
    try {
      await NutritionApi.autoAdjust(memberId: widget.memberId, planId: plan.id);
      if (!mounted) return;
      _showMessage('Smart targets applied');
      await _fetch(showLoading: false);
    } on NutritionApiException catch (e) {
      if (!mounted) return;
      _showMessage(e.message);
    } catch (_) {
      if (!mounted) return;
      _showMessage('Could not connect to server');
    } finally {
      if (mounted) setState(() => _isAdjusting = false);
    }
  }

  Future<void> _activatePlan(NutritionPlan plan) async {
    try {
      await NutritionApi.activatePlan(
        memberId: widget.memberId,
        planId: plan.id,
      );
      if (!mounted) return;
      _showMessage('${plan.planName} is now active');
      await _fetch(showLoading: false);
    } on NutritionApiException catch (e) {
      if (!mounted) return;
      _showMessage(e.message);
    } catch (_) {
      if (!mounted) return;
      _showMessage('Could not connect to server');
    }
  }

  Future<void> _deletePlan(NutritionPlan plan) async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Delete nutrition plan?'),
        content: Text(
          'This permanently deletes "${plan.planName}". Food log entries are kept.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: const Text('Cancel'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(true),
            style: FilledButton.styleFrom(backgroundColor: Colors.red),
            child: const Text('Delete'),
          ),
        ],
      ),
    );
    if (confirmed != true || !mounted) return;

    try {
      await NutritionApi.deletePlan(memberId: widget.memberId, planId: plan.id);
      if (!mounted) return;
      _showMessage('Nutrition plan deleted');
      await _fetch(showLoading: false);
    } on NutritionApiException catch (e) {
      if (!mounted) return;
      _showMessage(e.message);
    } catch (_) {
      if (!mounted) return;
      _showMessage('Could not connect to server');
    }
  }

  Future<void> _logWeighIn() async {
    final weights = _dashboard?.weightHistory ?? const <WeightEntry>[];
    final latest = weights.isNotEmpty ? weights.last : null;
    await showLogBodyMetricsSheet(
      context,
      userId: widget.memberId,
      previousValues: latest == null
          ? null
          : {
              'weight_kg': latest.weightKg,
              'height_cm': latest.heightCm,
              'bmi': latest.bmi,
            },
      onSaved: _refreshFoodLog,
    );
  }

  void _showMessage(String message) {
    ScaffoldMessenger.of(context)
      ..hideCurrentSnackBar()
      ..showSnackBar(SnackBar(content: Text(message)));
  }

  String _mealTypeForNow() {
    final hour = DateTime.now().hour;
    if (hour < 11) return 'breakfast';
    if (hour < 16) return 'lunch';
    if (hour < 21) return 'dinner';
    return 'snack';
  }

  @override
  Widget build(BuildContext context) {
    final hasPlan = _dashboard?.plan != null;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Nutrition'),
        actions: [
          IconButton(
            onPressed: () => _fetch(),
            tooltip: 'Refresh',
            icon: const Icon(Icons.refresh),
          ),
          IconButton(
            onPressed: () => _openPlanForm(),
            tooltip: 'New plan',
            icon: const Icon(Icons.add_box_outlined),
          ),
        ],
      ),
      floatingActionButton: _isLoading
          ? null
          : FloatingActionButton.extended(
              backgroundColor: AppColors.accent,
              foregroundColor: Colors.white,
              onPressed: hasPlan ? _scanFood : () => _openPlanForm(),
              icon: Icon(
                hasPlan ? Icons.qr_code_scanner : Icons.add,
                color: Colors.white,
              ),
              label: Text(
                hasPlan ? 'Scan food' : 'Create plan',
                style: const TextStyle(
                  color: Colors.white,
                  fontWeight: FontWeight.bold,
                ),
              ),
            ),
      body: _buildBody(),
    );
  }

  Widget _buildBody() {
    if (_isLoading) {
      return const Center(child: CircularProgressIndicator());
    }

    if (_error != null) {
      return _EmptyState(
        icon: Icons.cloud_off,
        title: 'Something went wrong',
        message: _error!,
        actionLabel: 'Retry',
        onAction: _fetch,
      );
    }

    final dashboard = _dashboard;
    if (dashboard == null) {
      return const SizedBox.shrink();
    }

    if (dashboard.plan == null) {
      return _NoPlanState(
        hasWeights: dashboard.weightHistory.isNotEmpty,
        onCreate: () => _openPlanForm(),
      );
    }

    return Center(
      child: ConstrainedBox(
        constraints: const BoxConstraints(maxWidth: 1000),
        child: Column(
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 8, 16, 4),
              child: _PlanHero(
                plan: dashboard.plan!,
                totals: dashboard.foodLog.totals,
                onTap: () => _tabController.animateTo(1),
              ),
            ),
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: 16),
              child: TabBar(
                controller: _tabController,
                labelColor: AppColors.accent,
                unselectedLabelColor: Theme.of(context)
                    .colorScheme
                    .onSurfaceVariant,
                indicatorColor: AppColors.accent,
                indicatorSize: TabBarIndicatorSize.tab,
                dividerColor: Colors.transparent,
                tabs: const [
                  Tab(text: 'Today'),
                  Tab(text: 'Plan'),
                  Tab(text: 'History'),
                ],
              ),
            ),
            Expanded(
              child: TabBarView(
                controller: _tabController,
                children: [
                  _buildTodayTab(dashboard),
                  _buildPlanTab(dashboard),
                  _buildHistoryTab(dashboard),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildTodayTab(NutritionDashboard dashboard) {
    final targets = dashboard.plan?.targets ?? const NutritionTargets();
    final totals = dashboard.foodLog.totals;

    return RefreshIndicator(
      onRefresh: () => _fetch(showLoading: false),
      child: ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.fromLTRB(16, 12, 16, 110),
        children: [
          _DateNavigator(
            date: _selectedDate,
            isToday: DateUtils.isSameDay(_selectedDate, _today),
            onPrevious: () => _changeDate(-1),
            onNext: () => _changeDate(1),
            onPick: _pickDate,
          ),
          const SizedBox(height: 12),
          _MacroProgressCard(totals: totals, targets: targets),
          const SizedBox(height: 16),
          ...mealTypeOptions.map(
            (mealType) => _MealGroupCard(
              mealType: mealType,
              entries: dashboard.foodLog.entries
                  .where((entry) => entry.mealType == mealType)
                  .toList(),
              onAdd: () => _openFoodForm(mealType: mealType),
              onEdit: (entry) => _openFoodForm(existing: entry),
              onDelete: _deleteFoodEntry,
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildPlanTab(NutritionDashboard dashboard) {
    final plan = dashboard.plan!;
    final weights = dashboard.weightHistory;

    return ListView(
      padding: const EdgeInsets.fromLTRB(16, 12, 16, 110),
      children: [
        _SmartAdjustmentCard(
          recommendation: dashboard.recommendation,
          isAdjusting: _isAdjusting,
          onApply: _applySmartAdjustment,
          onLogWeighIn: _logWeighIn,
          onEditPlan: () => _openPlanForm(plan: plan),
        ),
        const SizedBox(height: 16),
        _TargetsCard(
          plan: plan,
          onEdit: () => _openPlanForm(plan: plan),
        ),
        const SizedBox(height: 16),
        _WeightProgressCard(
          weights: weights,
          goalWeight: plan.goalWeightKg,
          onLogWeighIn: _logWeighIn,
        ),
        const SizedBox(height: 16),
        _PlanDetailsCard(
          plan: plan,
          onEdit: () => _openPlanForm(plan: plan),
          onDelete: () => _deletePlan(plan),
        ),
      ],
    );
  }

  Widget _buildHistoryTab(NutritionDashboard dashboard) {
    final plans = dashboard.plans;

    return ListView(
      padding: const EdgeInsets.fromLTRB(16, 12, 16, 110),
      children: [
        Row(
          children: [
            Expanded(
              child: Text(
                'Plan history',
                style: Theme.of(context).textTheme.titleMedium
                    ?.copyWith(fontWeight: FontWeight.bold),
              ),
            ),
            FilledButton.tonalIcon(
              onPressed: () => _openPlanForm(),
              icon: const Icon(Icons.add, size: 18),
              label: const Text('New plan'),
            ),
          ],
        ),
        const SizedBox(height: 4),
        Text(
          'Keep multiple phases and switch the active plan anytime.',
          style: Theme.of(context).textTheme.bodySmall
              ?.copyWith(color: Theme.of(context).colorScheme.onSurfaceVariant),
        ),
        const SizedBox(height: 12),
        if (plans.isEmpty)
          const Card(
            child: Padding(
              padding: EdgeInsets.all(24),
              child: Text('No plans yet. Create your first plan.'),
            ),
          )
        else
          ...plans.map(
            (plan) => _PlanHistoryCard(
              plan: plan,
              onEdit: () => _openPlanForm(plan: plan),
              onActivate: plan.isActive ? null : () => _activatePlan(plan),
              onDelete: () => _deletePlan(plan),
            ),
          ),
      ],
    );
  }
}

class _PlanHero extends StatelessWidget {
  const _PlanHero({
    required this.plan,
    required this.totals,
    required this.onTap,
  });

  final NutritionPlan plan;
  final MacroTotals totals;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final target = plan.dailyCalories;
    final consumed = totals.calories;
    final remaining = target == null ? null : target - consumed;
    final progress = target != null && target > 0
        ? (consumed / target).clamp(0.0, 1.0)
        : 0.0;

    return GestureDetector(
      onTap: onTap,
      child: Container(
        padding: const EdgeInsets.all(20),
        decoration: BoxDecoration(
          borderRadius: BorderRadius.circular(24),
          gradient: const LinearGradient(
            colors: [AppColors.accent, AppColors.accentSecondary],
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
          ),
          boxShadow: [
            BoxShadow(
              color: AppColors.accent.withValues(alpha: 0.25),
              blurRadius: 20,
              offset: const Offset(0, 8),
            ),
          ],
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Container(
                  width: 42,
                  height: 42,
                  decoration: BoxDecoration(
                    color: Colors.white.withValues(alpha: 0.2),
                    borderRadius: BorderRadius.circular(14),
                  ),
                  child: const Icon(Icons.restaurant_menu, color: Colors.white),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        plan.planName,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(
                          color: Colors.white,
                          fontSize: 19,
                          fontWeight: FontWeight.bold,
                        ),
                      ),
                      const SizedBox(height: 5),
                      Row(
                        children: [
                          _HeroChip(label: plan.goal),
                          if (plan.isActive) ...[
                            const SizedBox(width: 6),
                            const _HeroChip(label: 'Active'),
                          ],
                        ],
                      ),
                    ],
                  ),
                ),
                const Icon(Icons.chevron_right, color: Colors.white70),
              ],
            ),
            const SizedBox(height: 18),
            Row(
              children: [
                _HeroStat(value: _formatKcal(consumed), label: 'Eaten'),
                _HeroDivider(),
                _HeroStat(
                  value: target == null ? '—' : _formatKcal(target),
                  label: 'Target',
                ),
                _HeroDivider(),
                _HeroStat(
                  value: remaining == null ? '—' : _formatKcal(remaining.abs()),
                  label: remaining != null && remaining < 0
                      ? 'Over'
                      : 'Remaining',
                ),
              ],
            ),
            const SizedBox(height: 14),
            ClipRRect(
              borderRadius: BorderRadius.circular(8),
              child: LinearProgressIndicator(
                value: progress,
                minHeight: 7,
                backgroundColor: Colors.white.withValues(alpha: 0.25),
                valueColor: const AlwaysStoppedAnimation<Color>(Colors.white),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _HeroStat extends StatelessWidget {
  const _HeroStat({required this.value, required this.label});

  final String value;
  final String label;

  @override
  Widget build(BuildContext context) {
    return Expanded(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            value,
            style: const TextStyle(
              color: Colors.white,
              fontSize: 20,
              fontWeight: FontWeight.bold,
            ),
          ),
          const SizedBox(height: 2),
          Text(
            label,
            style: TextStyle(
              color: Colors.white.withValues(alpha: 0.8),
              fontSize: 11,
              fontWeight: FontWeight.w600,
              letterSpacing: 0.4,
            ),
          ),
        ],
      ),
    );
  }
}

class _HeroDivider extends StatelessWidget {
  @override
  Widget build(BuildContext context) {
    return Container(
      width: 1,
      height: 34,
      margin: const EdgeInsets.symmetric(horizontal: 12),
      color: Colors.white.withValues(alpha: 0.25),
    );
  }
}

class _HeroChip extends StatelessWidget {
  const _HeroChip({required this.label});

  final String label;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 3),
      decoration: BoxDecoration(
        color: Colors.white.withValues(alpha: 0.22),
        borderRadius: BorderRadius.circular(20),
      ),
      child: Text(
        label,
        style: const TextStyle(
          color: Colors.white,
          fontSize: 10,
          fontWeight: FontWeight.w700,
        ),
      ),
    );
  }
}

class _DateNavigator extends StatelessWidget {
  const _DateNavigator({
    required this.date,
    required this.isToday,
    required this.onPrevious,
    required this.onNext,
    required this.onPick,
  });

  final DateTime date;
  final bool isToday;
  final VoidCallback onPrevious;
  final VoidCallback onNext;
  final VoidCallback onPick;

  @override
  Widget build(BuildContext context) {
    return Row(
      children: [
        IconButton(
          onPressed: onPrevious,
          tooltip: 'Previous day',
          icon: const Icon(Icons.chevron_left),
        ),
        Expanded(
          child: InkWell(
            onTap: onPick,
            borderRadius: BorderRadius.circular(12),
            child: Padding(
              padding: const EdgeInsets.symmetric(vertical: 8),
              child: Column(
                children: [
                  Text(
                    _dateLabel(date),
                    style: Theme.of(context).textTheme.titleMedium
                        ?.copyWith(fontWeight: FontWeight.bold),
                  ),
                  const SizedBox(height: 2),
                  Text(
                    'Tap to change date',
                    style: Theme.of(context).textTheme.labelSmall?.copyWith(
                      color: Theme.of(context).colorScheme.onSurfaceVariant,
                    ),
                  ),
                ],
              ),
            ),
          ),
        ),
        IconButton(
          onPressed: isToday ? null : onNext,
          tooltip: 'Next day',
          icon: const Icon(Icons.chevron_right),
        ),
      ],
    );
  }
}

class _MacroProgressCard extends StatelessWidget {
  const _MacroProgressCard({required this.totals, required this.targets});

  final MacroTotals totals;
  final NutritionTargets targets;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final hasTargets = targets.hasValues;

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(18),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Icon(Icons.donut_large, color: AppColors.accent, size: 20),
                const SizedBox(width: 8),
                Text(
                  'Macros so far',
                  style: theme.textTheme.titleMedium?.copyWith(
                    fontWeight: FontWeight.bold,
                  ),
                ),
                const Spacer(),
                Text(
                  hasTargets ? 'Daily progress' : 'Set targets in Plan',
                  style: theme.textTheme.labelSmall?.copyWith(
                    color: theme.colorScheme.onSurfaceVariant,
                  ),
                ),
              ],
            ),
            const SizedBox(height: 16),
            _MacroBar(
              label: 'Protein',
              consumed: totals.proteinG,
              target: targets.proteinG,
              color: _proteinColor,
            ),
            const SizedBox(height: 14),
            _MacroBar(
              label: 'Carbs',
              consumed: totals.carbsG,
              target: targets.carbsG,
              color: _carbsColor,
            ),
            const SizedBox(height: 14),
            _MacroBar(
              label: 'Fats',
              consumed: totals.fatsG,
              target: targets.fatsG,
              color: _fatsColor,
            ),
          ],
        ),
      ),
    );
  }
}

class _MacroBar extends StatelessWidget {
  const _MacroBar({
    required this.label,
    required this.consumed,
    required this.target,
    required this.color,
  });

  final String label;
  final double consumed;
  final double? target;
  final Color color;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final progress = target != null && target! > 0
        ? (consumed / target!).clamp(0.0, 1.0)
        : 0.0;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          children: [
            Container(
              width: 9,
              height: 9,
              decoration: BoxDecoration(
                color: color,
                borderRadius: BorderRadius.circular(3),
              ),
            ),
            const SizedBox(width: 8),
            Text(
              label,
              style: theme.textTheme.labelMedium?.copyWith(
                fontWeight: FontWeight.w600,
              ),
            ),
            const Spacer(),
            Text(
              target == null
                  ? '${consumed.toStringAsFixed(0)} g'
                  : '${consumed.toStringAsFixed(0)} / ${target!.toStringAsFixed(0)} g',
              style: theme.textTheme.labelSmall?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
                fontWeight: FontWeight.w600,
              ),
            ),
          ],
        ),
        const SizedBox(height: 6),
        ClipRRect(
          borderRadius: BorderRadius.circular(4),
          child: LinearProgressIndicator(
            value: progress,
            minHeight: 7,
            backgroundColor: theme.colorScheme.surfaceContainerHighest,
            valueColor: AlwaysStoppedAnimation<Color>(color),
          ),
        ),
      ],
    );
  }
}

class _MealGroupCard extends StatelessWidget {
  const _MealGroupCard({
    required this.mealType,
    required this.entries,
    required this.onAdd,
    required this.onEdit,
    required this.onDelete,
  });

  final String mealType;
  final List<FoodLogEntry> entries;
  final VoidCallback onAdd;
  final ValueChanged<FoodLogEntry> onEdit;
  final ValueChanged<FoodLogEntry> onDelete;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final calories = entries.fold<double>(
      0,
      (sum, entry) => sum + entry.calories,
    );
    final (icon, color) = _mealMeta(mealType);

    return Card(
      margin: const EdgeInsets.only(bottom: 12),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 14, 8, 8),
        child: Column(
          children: [
            Row(
              children: [
                Container(
                  width: 34,
                  height: 34,
                  decoration: BoxDecoration(
                    color: color.withValues(alpha: 0.12),
                    borderRadius: BorderRadius.circular(10),
                  ),
                  child: Icon(icon, size: 18, color: color),
                ),
                const SizedBox(width: 10),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        mealTypeLabel(mealType),
                        style: theme.textTheme.titleSmall?.copyWith(
                          fontWeight: FontWeight.bold,
                        ),
                      ),
                      Text(
                        entries.isEmpty
                            ? 'No foods logged'
                            : '${_formatKcal(calories)} kcal',
                        style: theme.textTheme.labelSmall?.copyWith(
                          color: theme.colorScheme.onSurfaceVariant,
                        ),
                      ),
                    ],
                  ),
                ),
                IconButton(
                  onPressed: onAdd,
                  tooltip: 'Add food',
                  icon: const Icon(Icons.add_circle_outline),
                ),
              ],
            ),
            if (entries.isNotEmpty) ...[
              const Divider(height: 12),
              ...entries.map(
                (entry) => ListTile(
                  contentPadding: EdgeInsets.zero,
                  dense: true,
                  onTap: () => onEdit(entry),
                  title: Text(
                    entry.title,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: theme.textTheme.bodyMedium?.copyWith(
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                  subtitle: Text(
                    '${entry.portionLabel} · ${_formatKcal(entry.calories)} kcal',
                    style: theme.textTheme.labelSmall?.copyWith(
                      color: theme.colorScheme.onSurfaceVariant,
                    ),
                  ),
                  trailing: PopupMenuButton<String>(
                    tooltip: 'Food actions',
                    onSelected: (value) {
                      if (value == 'edit') {
                        onEdit(entry);
                      } else if (value == 'delete') {
                        onDelete(entry);
                      }
                    },
                    itemBuilder: (context) => const [
                      PopupMenuItem(value: 'edit', child: Text('Edit')),
                      PopupMenuItem(value: 'delete', child: Text('Delete')),
                    ],
                  ),
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }
}

class _SmartAdjustmentCard extends StatelessWidget {
  const _SmartAdjustmentCard({
    required this.recommendation,
    required this.isAdjusting,
    required this.onApply,
    required this.onLogWeighIn,
    required this.onEditPlan,
  });

  final NutritionRecommendation recommendation;
  final bool isAdjusting;
  final VoidCallback onApply;
  final VoidCallback onLogWeighIn;
  final VoidCallback onEditPlan;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final accent = _recommendationColor(recommendation);
    final canApply =
        recommendation.eligible && recommendation.hasSuggestion && !isAdjusting;

    return Container(
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        color: accent.withValues(alpha: 0.08),
        borderRadius: BorderRadius.circular(20),
        border: Border.all(color: accent.withValues(alpha: 0.25)),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Container(
                width: 36,
                height: 36,
                decoration: BoxDecoration(
                  color: accent.withValues(alpha: 0.14),
                  borderRadius: BorderRadius.circular(11),
                ),
                child: Icon(Icons.auto_awesome, color: accent, size: 20),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  recommendation.headline,
                  style: theme.textTheme.titleMedium?.copyWith(
                    fontWeight: FontWeight.bold,
                  ),
                ),
              ),
              _RecommendationStatus(status: recommendation.status),
            ],
          ),
          if (recommendation.message.isNotEmpty) ...[
            const SizedBox(height: 10),
            Text(
              recommendation.message,
              style: theme.textTheme.bodySmall?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
                height: 1.4,
              ),
            ),
          ],
          if (recommendation.trendKgPerWeek != null ||
              recommendation.latestWeightKg != null) ...[
            const SizedBox(height: 12),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                if (recommendation.latestWeightKg != null)
                  _InfoChip(
                    icon: Icons.monitor_weight_outlined,
                    label:
                        'Now ${recommendation.latestWeightKg!.toStringAsFixed(1)} kg',
                  ),
                if (recommendation.trendKgPerWeek != null)
                  _InfoChip(
                    icon: Icons.trending_up,
                    label:
                        'Trend ${_signed(recommendation.trendKgPerWeek!)} kg/wk',
                  ),
                if (recommendation.targetKgPerWeek != 0)
                  _InfoChip(
                    icon: Icons.flag_outlined,
                    label:
                        'Target ${_signed(recommendation.targetKgPerWeek)} kg/wk',
                  ),
                if (recommendation.weeksToGoal != null)
                  _InfoChip(
                    icon: Icons.schedule,
                    label:
                        '~${recommendation.weeksToGoal!.toStringAsFixed(1)} weeks to goal',
                  ),
              ],
            ),
          ],
          if (recommendation.hasSuggestion &&
              (recommendation.eligible ||
                  recommendation.status == 'cooldown')) ...[
            const SizedBox(height: 14),
            const Divider(height: 1),
            const SizedBox(height: 12),
            Text(
              'Suggested targets',
              style: theme.textTheme.labelMedium?.copyWith(
                fontWeight: FontWeight.w700,
                color: theme.colorScheme.onSurfaceVariant,
              ),
            ),
            const SizedBox(height: 8),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                _SuggestionChip(
                  label: 'Calories',
                  value:
                      '${recommendation.suggested.calories?.round() ?? '—'} kcal',
                  delta: recommendation.deltaCalories,
                ),
                _SuggestionChip(
                  label: 'Protein',
                  value:
                      '${recommendation.suggested.proteinG?.round() ?? '—'} g',
                ),
                _SuggestionChip(
                  label: 'Carbs',
                  value: '${recommendation.suggested.carbsG?.round() ?? '—'} g',
                ),
                _SuggestionChip(
                  label: 'Fats',
                  value: '${recommendation.suggested.fatsG?.round() ?? '—'} g',
                ),
              ],
            ),
          ],
          const SizedBox(height: 14),
          Row(
            children: [
              if (canApply)
                Expanded(
                  child: FilledButton.icon(
                    onPressed: onApply,
                    style: FilledButton.styleFrom(
                      backgroundColor: accent,
                      foregroundColor: Colors.white,
                    ),
                    icon: isAdjusting
                        ? const SizedBox(
                            width: 16,
                            height: 16,
                            child: CircularProgressIndicator(
                              strokeWidth: 2,
                              color: Colors.white,
                            ),
                          )
                        : const Icon(Icons.auto_fix_high, size: 18),
                    label: Text(
                      isAdjusting ? 'Adjusting…' : 'Apply smart targets',
                    ),
                  ),
                )
              else if (recommendation.status == 'insufficient_data' ||
                  recommendation.status == 'cooldown')
                Expanded(
                  child: OutlinedButton.icon(
                    onPressed: onLogWeighIn,
                    icon: const Icon(Icons.monitor_weight_outlined, size: 18),
                    label: const Text('Log weigh-in'),
                  ),
                )
              else
                Expanded(
                  child: OutlinedButton.icon(
                    onPressed: onEditPlan,
                    icon: const Icon(Icons.tune, size: 18),
                    label: const Text('Review plan settings'),
                  ),
                ),
            ],
          ),
        ],
      ),
    );
  }
}

class _RecommendationStatus extends StatelessWidget {
  const _RecommendationStatus({required this.status});

  final String status;

  @override
  Widget build(BuildContext context) {
    final label = switch (status) {
      'ready' => 'READY',
      'applied' => 'APPLIED',
      'at_goal' => 'AT GOAL',
      'cooldown' => 'COOLDOWN',
      'disabled' => 'OFF',
      'no_plan' => 'SETUP',
      _ => 'LEARNING',
    };
    final color = switch (status) {
      'ready' || 'applied' => AppColors.accent,
      'at_goal' => _goalColor,
      'disabled' || 'cooldown' => Colors.blueGrey,
      _ => Colors.blue,
    };

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
      decoration: BoxDecoration(
        color: color.withValues(alpha: 0.14),
        borderRadius: BorderRadius.circular(20),
      ),
      child: Text(
        label,
        style: TextStyle(
          color: color,
          fontSize: 9,
          fontWeight: FontWeight.w800,
          letterSpacing: 0.5,
        ),
      ),
    );
  }
}

class _InfoChip extends StatelessWidget {
  const _InfoChip({required this.icon, required this.label});

  final IconData icon;
  final String label;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
      decoration: BoxDecoration(
        color: theme.colorScheme.surfaceContainerHighest,
        borderRadius: BorderRadius.circular(20),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(icon, size: 13, color: theme.colorScheme.onSurfaceVariant),
          const SizedBox(width: 5),
          Text(
            label,
            style: theme.textTheme.labelSmall?.copyWith(
              fontWeight: FontWeight.w600,
              color: theme.colorScheme.onSurfaceVariant,
            ),
          ),
        ],
      ),
    );
  }
}

class _SuggestionChip extends StatelessWidget {
  const _SuggestionChip({
    required this.label,
    required this.value,
    this.delta = 0,
  });

  final String label;
  final String value;
  final int delta;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 7),
      decoration: BoxDecoration(
        color: theme.cardTheme.color,
        borderRadius: BorderRadius.circular(10),
        border: Border.all(color: theme.dividerColor.withValues(alpha: 0.5)),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(
            '$label ',
            style: theme.textTheme.labelSmall?.copyWith(
              color: theme.colorScheme.onSurfaceVariant,
            ),
          ),
          Text(
            value,
            style: theme.textTheme.labelMedium?.copyWith(
              fontWeight: FontWeight.bold,
            ),
          ),
          if (delta != 0) ...[
            const SizedBox(width: 5),
            Text(
              '${delta > 0 ? '+' : ''}$delta',
              style: theme.textTheme.labelSmall?.copyWith(
                color: delta > 0 ? _goalColor : AppColors.accent,
                fontWeight: FontWeight.w700,
              ),
            ),
          ],
        ],
      ),
    );
  }
}

class _TargetsCard extends StatelessWidget {
  const _TargetsCard({required this.plan, required this.onEdit});

  final NutritionPlan plan;
  final VoidCallback onEdit;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(18),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Icon(Icons.track_changes, color: AppColors.accent, size: 20),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    'Daily targets',
                    style: theme.textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.bold,
                    ),
                  ),
                ),
                TextButton.icon(
                  onPressed: onEdit,
                  icon: const Icon(Icons.edit_outlined, size: 16),
                  label: const Text('Edit'),
                ),
              ],
            ),
            const SizedBox(height: 6),
            Row(
              crossAxisAlignment: CrossAxisAlignment.end,
              children: [
                Text(
                  plan.dailyCalories == null
                      ? '—'
                      : plan.dailyCalories!.toStringAsFixed(0),
                  style: theme.textTheme.displaySmall?.copyWith(
                    fontWeight: FontWeight.bold,
                    color: AppColors.accent,
                    height: 1,
                  ),
                ),
                const SizedBox(width: 6),
                Padding(
                  padding: const EdgeInsets.only(bottom: 4),
                  child: Text(
                    'kcal / day',
                    style: theme.textTheme.bodySmall?.copyWith(
                      color: theme.colorScheme.onSurfaceVariant,
                    ),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 16),
            Row(
              children: [
                Expanded(
                  child: _MacroTile(
                    label: 'Protein',
                    value: plan.proteinG,
                    color: _proteinColor,
                  ),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: _MacroTile(
                    label: 'Carbs',
                    value: plan.carbsG,
                    color: _carbsColor,
                  ),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: _MacroTile(
                    label: 'Fats',
                    value: plan.fatsG,
                    color: _fatsColor,
                  ),
                ),
              ],
            ),
            if (plan.adjustmentNote != null) ...[
              const SizedBox(height: 14),
              Container(
                width: double.infinity,
                padding: const EdgeInsets.all(10),
                decoration: BoxDecoration(
                  color: AppColors.accent.withValues(alpha: 0.08),
                  borderRadius: BorderRadius.circular(10),
                ),
                child: Text(
                  plan.adjustmentNote!,
                  style: theme.textTheme.labelSmall?.copyWith(
                    color: theme.colorScheme.onSurfaceVariant,
                  ),
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }
}

class _MacroTile extends StatelessWidget {
  const _MacroTile({
    required this.label,
    required this.value,
    required this.color,
  });

  final String label;
  final double? value;
  final Color color;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Container(
      padding: const EdgeInsets.symmetric(vertical: 12),
      decoration: BoxDecoration(
        color: color.withValues(alpha: 0.09),
        borderRadius: BorderRadius.circular(12),
      ),
      child: Column(
        children: [
          Text(
            value == null ? '—' : '${value!.toStringAsFixed(0)} g',
            style: theme.textTheme.titleMedium?.copyWith(
              fontWeight: FontWeight.bold,
              color: color,
            ),
          ),
          const SizedBox(height: 2),
          Text(
            label,
            style: theme.textTheme.labelSmall?.copyWith(
              color: theme.colorScheme.onSurfaceVariant,
            ),
          ),
        ],
      ),
    );
  }
}

class _WeightProgressCard extends StatelessWidget {
  const _WeightProgressCard({
    required this.weights,
    required this.goalWeight,
    required this.onLogWeighIn,
  });

  final List<WeightEntry> weights;
  final double? goalWeight;
  final VoidCallback onLogWeighIn;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final ordered = List<WeightEntry>.from(weights)
      ..sort((a, b) {
        final da = a.recordedAt;
        final db = b.recordedAt;
        if (da == null || db == null) return 0;
        return da.compareTo(db);
      });
    final starting = ordered.isNotEmpty ? ordered.first.weightKg : null;
    final current = ordered.isNotEmpty ? ordered.last.weightKg : null;
    final canShow = ordered.length >= 2 && goalWeight != null;
    final progress = _goalProgress(
      starting: starting,
      current: current,
      goal: goalWeight,
    );

    return Card(
      child: Padding(
        padding: const EdgeInsets.fromLTRB(18, 18, 18, 14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Icon(
                  Icons.monitor_weight_outlined,
                  color: AppColors.accent,
                  size: 20,
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    'Weight progress',
                    style: theme.textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.bold,
                    ),
                  ),
                ),
                TextButton.icon(
                  onPressed: onLogWeighIn,
                  icon: const Icon(Icons.add, size: 16),
                  label: const Text('Weigh-in'),
                ),
              ],
            ),
            const SizedBox(height: 10),
            Row(
              children: [
                Expanded(
                  child: _WeightStat(label: 'Starting', value: starting),
                ),
                Expanded(
                  child: _WeightStat(
                    label: 'Current',
                    value: current,
                    highlight: true,
                  ),
                ),
                Expanded(
                  child: _WeightStat(label: 'Goal', value: goalWeight),
                ),
              ],
            ),
            const SizedBox(height: 12),
            if (canShow) ...[
              ClipRRect(
                borderRadius: BorderRadius.circular(4),
                child: LinearProgressIndicator(
                  value: progress,
                  minHeight: 9,
                  backgroundColor: theme.colorScheme.surfaceContainerHighest,
                  valueColor: const AlwaysStoppedAnimation<Color>(
                    AppColors.accent,
                  ),
                ),
              ),
              const SizedBox(height: 7),
              Text(
                '${(progress * 100).toStringAsFixed(0)}% of the way from starting to goal',
                style: theme.textTheme.labelSmall?.copyWith(
                  color: theme.colorScheme.onSurfaceVariant,
                ),
              ),
            ] else
              Text(
                'Log at least two weigh-ins and set a goal weight to unlock progress tracking.',
                style: theme.textTheme.bodySmall?.copyWith(
                  color: theme.colorScheme.onSurfaceVariant,
                  fontStyle: FontStyle.italic,
                ),
              ),
            if (canShow && ordered.length >= 2) ...[
              const SizedBox(height: 14),
              _WeightChart(entries: ordered, goalWeight: goalWeight!),
            ],
          ],
        ),
      ),
    );
  }
}

class _WeightStat extends StatelessWidget {
  const _WeightStat({
    required this.label,
    required this.value,
    this.highlight = false,
  });

  final String label;
  final double? value;
  final bool highlight;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          label,
          style: theme.textTheme.labelSmall?.copyWith(
            color: theme.colorScheme.onSurfaceVariant,
          ),
        ),
        const SizedBox(height: 3),
        Text(
          value == null ? '—' : '${value!.toStringAsFixed(1)} kg',
          style: theme.textTheme.titleMedium?.copyWith(
            fontWeight: FontWeight.bold,
            color: highlight ? AppColors.accent : null,
          ),
        ),
      ],
    );
  }
}

class _WeightChart extends StatelessWidget {
  const _WeightChart({required this.entries, required this.goalWeight});

  final List<WeightEntry> entries;
  final double goalWeight;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final spots = <FlSpot>[
      for (var i = 0; i < entries.length; i++)
        FlSpot(i.toDouble(), entries[i].weightKg),
    ];
    if (spots.length < 2) return const SizedBox.shrink();

    final goalSpots = [
      FlSpot(0, goalWeight),
      FlSpot((spots.length - 1).toDouble(), goalWeight),
    ];
    final values = spots.map((spot) => spot.y).toList();
    final minY = math.min(values.reduce(math.min), goalWeight) - 2;
    final maxY = math.max(values.reduce(math.max), goalWeight) + 2;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          'Weight vs goal (kg)',
          style: theme.textTheme.labelMedium?.copyWith(
            fontWeight: FontWeight.w700,
            color: theme.colorScheme.onSurfaceVariant,
          ),
        ),
        const SizedBox(height: 12),
        SizedBox(
          height: 190,
          child: LineChart(
            LineChartData(
              minY: minY,
              maxY: maxY,
              gridData: FlGridData(
                show: true,
                drawVerticalLine: false,
                getDrawingHorizontalLine: (_) => FlLine(
                  color: theme.dividerColor.withValues(alpha: 0.4),
                  strokeWidth: 1,
                ),
              ),
              titlesData: FlTitlesData(
                topTitles: const AxisTitles(
                  sideTitles: SideTitles(showTitles: false),
                ),
                rightTitles: const AxisTitles(
                  sideTitles: SideTitles(showTitles: false),
                ),
                leftTitles: AxisTitles(
                  sideTitles: SideTitles(
                    showTitles: true,
                    reservedSize: 36,
                    getTitlesWidget: (value, meta) => Text(
                      value.toStringAsFixed(0),
                      style: theme.textTheme.labelSmall,
                    ),
                  ),
                ),
                bottomTitles: AxisTitles(
                  sideTitles: SideTitles(
                    showTitles: true,
                    reservedSize: 26,
                    interval: math.max(1, (spots.length / 4).ceilToDouble()),
                    getTitlesWidget: (value, meta) {
                      final index = value.toInt();
                      if (index < 0 || index >= entries.length) {
                        return const SizedBox.shrink();
                      }
                      final date = entries[index].recordedAt;
                      if (date == null) return const SizedBox.shrink();
                      return Padding(
                        padding: const EdgeInsets.only(top: 6),
                        child: Text(
                          '${date.month}/${date.day}',
                          style: theme.textTheme.labelSmall,
                        ),
                      );
                    },
                  ),
                ),
              ),
              borderData: FlBorderData(show: false),
              lineBarsData: [
                LineChartBarData(
                  spots: spots,
                  isCurved: true,
                  curveSmoothness: 0.25,
                  color: AppColors.accent,
                  barWidth: 3,
                  dotData: FlDotData(
                    show: true,
                    getDotPainter: (spot, percent, bar, index) =>
                        FlDotCirclePainter(
                          radius: 3.5,
                          color: AppColors.accent,
                          strokeWidth: 2,
                          strokeColor: theme.colorScheme.surface,
                        ),
                  ),
                  belowBarData: BarAreaData(
                    show: true,
                    color: AppColors.accent.withValues(alpha: 0.13),
                  ),
                ),
                LineChartBarData(
                  spots: goalSpots,
                  isCurved: false,
                  color: _goalColor,
                  barWidth: 2,
                  dashArray: [6, 4],
                  dotData: const FlDotData(show: false),
                  belowBarData: BarAreaData(show: false),
                ),
              ],
            ),
          ),
        ),
        const SizedBox(height: 8),
        Row(
          mainAxisAlignment: MainAxisAlignment.center,
          children: const [
            _ChartLegend(color: AppColors.accent, label: 'Your weight'),
            SizedBox(width: 18),
            _ChartLegend(color: _goalColor, label: 'Goal', dashed: true),
          ],
        ),
      ],
    );
  }
}

class _ChartLegend extends StatelessWidget {
  const _ChartLegend({
    required this.color,
    required this.label,
    this.dashed = false,
  });

  final Color color;
  final String label;
  final bool dashed;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        if (dashed)
          Row(
            children: [
              for (var i = 0; i < 3; i++) ...[
                Container(
                  width: 6,
                  height: 3,
                  decoration: BoxDecoration(
                    color: color,
                    borderRadius: BorderRadius.circular(2),
                  ),
                ),
                if (i < 2) const SizedBox(width: 2),
              ],
            ],
          )
        else
          Container(
            width: 22,
            height: 3,
            decoration: BoxDecoration(
              color: color,
              borderRadius: BorderRadius.circular(2),
            ),
          ),
        const SizedBox(width: 6),
        Text(label, style: theme.textTheme.labelSmall),
      ],
    );
  }
}

class _PlanDetailsCard extends StatelessWidget {
  const _PlanDetailsCard({
    required this.plan,
    required this.onEdit,
    required this.onDelete,
  });

  final NutritionPlan plan;
  final VoidCallback onEdit;
  final VoidCallback onDelete;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(18),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Icon(Icons.tune, color: AppColors.accent, size: 20),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    'Plan settings',
                    style: theme.textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.bold,
                    ),
                  ),
                ),
                IconButton(
                  onPressed: onEdit,
                  tooltip: 'Edit plan',
                  icon: const Icon(Icons.edit_outlined),
                ),
              ],
            ),
            const SizedBox(height: 8),
            _DetailRow(
              icon: Icons.local_fire_department_outlined,
              label: 'Meals per day',
              value: '${plan.mealsPerDay}',
            ),
            _DetailRow(
              icon: Icons.directions_run,
              label: 'Activity level',
              value: plan.activityLabel,
            ),
            _DetailRow(
              icon: Icons.auto_awesome,
              label: 'Smart adjustments',
              value: plan.autoAdjust ? 'On' : 'Off',
            ),
            if (plan.lastAdjustedAt != null)
              _DetailRow(
                icon: Icons.update,
                label: 'Last adjusted',
                value: DateFormat('MMM d, yyyy').format(plan.lastAdjustedAt!),
              ),
            if (plan.notes.isNotEmpty) ...[
              const SizedBox(height: 8),
              const Divider(),
              const SizedBox(height: 8),
              Text(
                'Notes',
                style: theme.textTheme.labelMedium?.copyWith(
                  fontWeight: FontWeight.w700,
                  color: theme.colorScheme.onSurfaceVariant,
                ),
              ),
              const SizedBox(height: 4),
              Text(
                plan.notes,
                style: theme.textTheme.bodySmall?.copyWith(height: 1.5),
              ),
            ],
            const SizedBox(height: 14),
            OutlinedButton.icon(
              onPressed: onDelete,
              style: OutlinedButton.styleFrom(
                foregroundColor: Colors.red,
                side: BorderSide(color: Colors.red.withValues(alpha: 0.4)),
              ),
              icon: const Icon(Icons.delete_outline, size: 18),
              label: const Text('Delete this plan'),
            ),
          ],
        ),
      ),
    );
  }
}

class _DetailRow extends StatelessWidget {
  const _DetailRow({
    required this.icon,
    required this.label,
    required this.value,
  });

  final IconData icon;
  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 5),
      child: Row(
        children: [
          Icon(icon, size: 17, color: theme.colorScheme.onSurfaceVariant),
          const SizedBox(width: 8),
          Expanded(
            child: Text(
              label,
              style: theme.textTheme.bodySmall?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
              ),
            ),
          ),
          Text(
            value,
            style: theme.textTheme.bodySmall?.copyWith(
              fontWeight: FontWeight.w700,
            ),
          ),
        ],
      ),
    );
  }
}

class _PlanHistoryCard extends StatelessWidget {
  const _PlanHistoryCard({
    required this.plan,
    required this.onEdit,
    required this.onActivate,
    required this.onDelete,
  });

  final NutritionPlan plan;
  final VoidCallback onEdit;
  final VoidCallback? onActivate;
  final VoidCallback onDelete;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final updated = plan.lastUpdatedAt;

    return Card(
      margin: const EdgeInsets.only(bottom: 10),
      child: InkWell(
        onTap: onEdit,
        borderRadius: BorderRadius.circular(16),
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 14, 6, 14),
          child: Row(
            children: [
              Container(
                width: 44,
                height: 44,
                decoration: BoxDecoration(
                  color: AppColors.accent.withValues(alpha: 0.1),
                  borderRadius: BorderRadius.circular(13),
                ),
                child: Icon(
                  plan.isActive ? Icons.bolt : Icons.history,
                  color: AppColors.accent,
                ),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        Flexible(
                          child: Text(
                            plan.planName,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: theme.textTheme.titleSmall?.copyWith(
                              fontWeight: FontWeight.bold,
                            ),
                          ),
                        ),
                        if (plan.isActive) ...[
                          const SizedBox(width: 6),
                          Container(
                            padding: const EdgeInsets.symmetric(
                              horizontal: 7,
                              vertical: 2,
                            ),
                            decoration: BoxDecoration(
                              color: _goalColor.withValues(alpha: 0.13),
                              borderRadius: BorderRadius.circular(20),
                            ),
                            child: const Text(
                              'ACTIVE',
                              style: TextStyle(
                                color: _goalColor,
                                fontSize: 8,
                                fontWeight: FontWeight.w800,
                              ),
                            ),
                          ),
                        ],
                      ],
                    ),
                    const SizedBox(height: 3),
                    Text(
                      '${plan.goal} · ${plan.dailyCalories == null ? '—' : plan.dailyCalories!.toStringAsFixed(0)} kcal',
                      style: theme.textTheme.labelSmall?.copyWith(
                        color: theme.colorScheme.onSurfaceVariant,
                      ),
                    ),
                    if (updated != null) ...[
                      const SizedBox(height: 2),
                      Text(
                        'Updated ${DateFormat('MMM d, yyyy').format(updated)}',
                        style: theme.textTheme.labelSmall?.copyWith(
                          color: theme.colorScheme.onSurfaceVariant,
                        ),
                      ),
                    ],
                  ],
                ),
              ),
              PopupMenuButton<String>(
                tooltip: 'Plan actions',
                onSelected: (value) {
                  if (value == 'edit') {
                    onEdit();
                  } else if (value == 'activate') {
                    onActivate?.call();
                  } else if (value == 'delete') {
                    onDelete();
                  }
                },
                itemBuilder: (context) => [
                  const PopupMenuItem(value: 'edit', child: Text('Edit')),
                  if (onActivate != null)
                    const PopupMenuItem(
                      value: 'activate',
                      child: Text('Set active'),
                    ),
                  const PopupMenuItem(value: 'delete', child: Text('Delete')),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _NoPlanState extends StatelessWidget {
  const _NoPlanState({required this.hasWeights, required this.onCreate});

  final bool hasWeights;
  final VoidCallback onCreate;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Center(
      child: SingleChildScrollView(
        padding: const EdgeInsets.all(28),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Container(
              width: 92,
              height: 92,
              decoration: BoxDecoration(
                gradient: const LinearGradient(
                  colors: [AppColors.accent, AppColors.accentSecondary],
                ),
                borderRadius: BorderRadius.circular(28),
              ),
              child: const Icon(
                Icons.restaurant_menu,
                color: Colors.white,
                size: 44,
              ),
            ),
            const SizedBox(height: 22),
            Text(
              'Build your nutrition plan',
              style: theme.textTheme.headlineSmall?.copyWith(
                fontWeight: FontWeight.bold,
              ),
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 8),
            Text(
              hasWeights
                  ? 'Use your weight history to set smart calorie and macro targets, then scan packaged foods to track them.'
                  : 'Set calorie and macro targets, log your meals, and scan barcodes to track packaged foods.',
              style: theme.textTheme.bodyMedium?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
                height: 1.5,
              ),
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 24),
            FilledButton.icon(
              onPressed: onCreate,
              style: FilledButton.styleFrom(
                backgroundColor: AppColors.accent,
                foregroundColor: Colors.white,
                padding: const EdgeInsets.symmetric(
                  horizontal: 24,
                  vertical: 14,
                ),
              ),
              icon: const Icon(Icons.add),
              label: const Text('Create nutrition plan'),
            ),
          ],
        ),
      ),
    );
  }
}

class _EmptyState extends StatelessWidget {
  const _EmptyState({
    required this.icon,
    required this.title,
    required this.message,
    this.actionLabel,
    this.onAction,
  });

  final IconData icon;
  final String title;
  final String message;
  final String? actionLabel;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(32),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(icon, size: 56, color: theme.colorScheme.primary),
            const SizedBox(height: 16),
            Text(title, style: theme.textTheme.headlineSmall),
            const SizedBox(height: 8),
            Text(
              message,
              style: theme.textTheme.bodyMedium?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
              ),
              textAlign: TextAlign.center,
            ),
            if (actionLabel != null && onAction != null) ...[
              const SizedBox(height: 20),
              ElevatedButton(
                onPressed: onAction,
                style: ElevatedButton.styleFrom(
                  backgroundColor: AppColors.accent,
                  foregroundColor: Colors.white,
                ),
                child: Text(actionLabel!),
              ),
            ],
          ],
        ),
      ),
    );
  }
}

Color _recommendationColor(NutritionRecommendation recommendation) {
  if (recommendation.eligible) return AppColors.accent;
  return switch (recommendation.status) {
    'at_goal' => _goalColor,
    'disabled' => Colors.blueGrey,
    'cooldown' => Colors.blueGrey,
    'no_plan' => Colors.blue,
    _ => Colors.blue,
  };
}

(IconData, Color) _mealMeta(String mealType) {
  return switch (mealType) {
    'breakfast' => (Icons.wb_sunny_outlined, const Color(0xFFFFA726)),
    'lunch' => (Icons.lunch_dining_outlined, const Color(0xFF29B6F6)),
    'dinner' => (Icons.nightlight_outlined, const Color(0xFF7E57C2)),
    _ => (Icons.cookie_outlined, const Color(0xFF8D6E63)),
  };
}

String _dateLabel(DateTime date) {
  final today = DateUtils.dateOnly(DateTime.now());
  final day = DateUtils.dateOnly(date);
  if (day == today) return 'Today';
  if (day == today.subtract(const Duration(days: 1))) return 'Yesterday';
  if (day.year == today.year) return DateFormat('EEE, MMM d').format(date);
  return DateFormat('MMM d, yyyy').format(date);
}

String _formatKcal(num value) {
  final rounded = value.round();
  return rounded.toString();
}

String _signed(double value, {int decimals = 1}) {
  if (value == 0) return '0.${'0' * decimals}';
  final text = value.abs().toStringAsFixed(decimals);
  return value > 0 ? '+$text' : '-$text';
}

double _goalProgress({
  required double? starting,
  required double? current,
  required double? goal,
}) {
  if (starting == null || current == null || goal == null) return 0;
  if (goal == starting) return current == goal ? 1 : 0;
  return ((current - starting) / (goal - starting)).clamp(0.0, 1.0);
}
