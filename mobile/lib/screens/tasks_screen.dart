import 'package:flutter/material.dart';

import '../ui/language.dart';

import '../api/udo_api.dart';
import '../ui/udo_badges.dart';
import '../ui/udo_notice.dart';
import '../ui/udo_time.dart';
import '../ui/udo_theme.dart';

class TasksScreen extends StatefulWidget {
  const TasksScreen({super.key, required this.api, required this.token});

  final UdoApi api;
  final String token;

  @override
  State<TasksScreen> createState() => _TasksScreenState();
}

class _TasksScreenState extends State<TasksScreen> {
  String _status = 'today';
  int _page = 1;
  late Future<PaginatedResult<FollowUpTask>> _result = _load()..ignore();

  Future<PaginatedResult<FollowUpTask>> _load() async {
    try {
      return await widget.api.fetchTasks(
        widget.token,
        status: _status,
        page: _page,
      );
    } on UdoApiException catch (error) {
      if (mounted &&
          error.status == 401 &&
          ModalRoute.isCurrentOf(context) == true) {
        Navigator.of(context).pop(error.message);
      }
      rethrow;
    }
  }

  void _reload({int? page}) {
    setState(() {
      _page = page ?? _page;
      _result = _load()..ignore();
    });
  }

  Future<void> _edit(FollowUpTask task) async {
    final updated = await showDialog<Object>(
      context: context,
      builder: (_) =>
          _TaskUpdateDialog(api: widget.api, token: widget.token, task: task),
    );
    if (!mounted) return;
    if (updated is String) {
      Navigator.of(context).pop(updated);
    } else if (updated == true) {
      _reload(page: 1);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(context.tr('Follow-up tasks'))),
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(UdoTheme.space4),
          child: Column(
            children: [
              DropdownButtonFormField<String>(
                initialValue: _status,
                isExpanded: true,
                decoration: InputDecoration(
                  labelText: context.tr('Show tasks'),
                ),
                items: [
                  DropdownMenuItem(
                    value: 'today',
                    child: Text(context.tr('Due today')),
                  ),
                  DropdownMenuItem(
                    value: 'open',
                    child: Text(context.tr('Pending and delayed')),
                  ),
                  DropdownMenuItem(
                    value: 'overdue',
                    child: Text(context.tr('Overdue')),
                  ),
                  DropdownMenuItem(
                    value: 'completed',
                    child: Text(context.tr('Completed')),
                  ),
                  DropdownMenuItem(
                    value: 'escalated',
                    child: Text(context.tr('Escalated')),
                  ),
                ],
                onChanged: (value) {
                  if (value == null) return;
                  _status = value;
                  _reload(page: 1);
                },
              ),
              const SizedBox(height: UdoTheme.space4),
              Expanded(
                child: FutureBuilder<PaginatedResult<FollowUpTask>>(
                  future: _result,
                  builder: (context, snapshot) {
                    if (snapshot.connectionState != ConnectionState.done) {
                      return Center(child: CircularProgressIndicator());
                    }
                    if (snapshot.hasError) {
                      final error = snapshot.error;
                      return ErrorStateCard(
                        message: error is UdoApiException
                            ? error.message
                            : context.tr('Unable to load tasks.'),
                        onRetry: _reload,
                      );
                    }
                    final page = snapshot.data!;
                    if (page.items.isEmpty) {
                      return Center(
                        child: Text(context.tr('No tasks match this filter.')),
                      );
                    }
                    return ListView(
                      children: [
                        for (final task in page.items)
                          Card(
                            child: ListTile(
                              title: Text(context.tr(task.subject)),
                              subtitle: Text(
                                [
                                  if (task.leadName != null) task.leadName!,
                                  context.tr(task.status),
                                  if (task.escalated) context.tr('Escalated'),
                                  if (task.dueAt != null)
                                    formatIstDateTime(context, task.dueAt!),
                                ].join(' · '),
                              ),
                              trailing: const Icon(Icons.edit_outlined),
                              onTap: () => _edit(task),
                            ),
                          ),
                        if (page.lastPage > 1)
                          Row(
                            mainAxisAlignment: MainAxisAlignment.spaceBetween,
                            children: [
                              TextButton(
                                onPressed: _page > 1
                                    ? () => _reload(page: _page - 1)
                                    : null,
                                child: Text(context.tr('Previous')),
                              ),
                              TextButton(
                                onPressed: _page < page.lastPage
                                    ? () => _reload(page: _page + 1)
                                    : null,
                                child: Text(context.tr('Next')),
                              ),
                            ],
                          ),
                      ],
                    );
                  },
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _TaskUpdateDialog extends StatefulWidget {
  const _TaskUpdateDialog({
    required this.api,
    required this.token,
    required this.task,
  });

  final UdoApi api;
  final String token;
  final FollowUpTask task;

  @override
  State<_TaskUpdateDialog> createState() => _TaskUpdateDialogState();
}

class _TaskUpdateDialogState extends State<_TaskUpdateDialog> {
  final _form = GlobalKey<FormState>();
  late String _status = widget.task.status;
  late String _remarks = widget.task.remarks ?? '';
  DateTime? _dueIst;
  bool _escalate = false;
  bool _saving = false;
  String? _error;

  Future<void> _pickDueDate() async {
    final due = _dueIst ?? indiaWallTime(widget.task.dueAt ?? DateTime.now());
    final date = await showDatePicker(
      context: context,
      initialDate: DateTime(due.year, due.month, due.day),
      firstDate: DateTime(2000),
      lastDate: DateTime(2100),
    );
    if (date == null || !mounted) return;
    final time = await showTimePicker(
      context: context,
      initialTime: TimeOfDay(hour: due.hour, minute: due.minute),
    );
    if (time == null || !mounted) return;
    setState(
      () => _dueIst = DateTime.utc(
        date.year,
        date.month,
        date.day,
        time.hour,
        time.minute,
      ),
    );
  }

  Future<void> _save() async {
    if (!_form.currentState!.validate()) return;
    _form.currentState!.save();
    setState(() => _saving = true);
    try {
      await widget.api.updateTask(widget.token, widget.task.id, {
        'status': _status,
        'remarks': _remarks.trim(),
        'escalate': _escalate,
        if (_dueIst != null)
          'due_at': _dueIst!.toIso8601String().substring(0, 16),
      });
      if (mounted) Navigator.of(context).pop(true);
    } on UdoApiException catch (error) {
      if (!mounted) return;
      if (error.status == 401) {
        Navigator.of(context).pop(error.message);
      } else {
        setState(() => _error = error.message);
      }
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final initialDue = widget.task.dueAt;
    final due =
        _dueIst ?? (initialDue == null ? null : indiaWallTime(initialDue));
    return AlertDialog(
      title: Text(context.tr(widget.task.subject)),
      content: SingleChildScrollView(
        child: Form(
          key: _form,
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              if (_error != null) UdoNotice(_error!, isError: true),
              DropdownButtonFormField<String>(
                initialValue: _status,
                decoration: InputDecoration(labelText: context.tr('Status')),
                items: [
                  DropdownMenuItem(
                    value: 'pending',
                    child: Text(context.tr('Pending')),
                  ),
                  DropdownMenuItem(
                    value: 'delayed',
                    child: Text(context.tr('Delayed')),
                  ),
                  DropdownMenuItem(
                    value: 'completed',
                    child: Text(context.tr('Completed')),
                  ),
                ],
                onChanged: (value) => setState(() {
                  _status = value!;
                  if (_status == 'completed') _escalate = false;
                }),
              ),
              TextFormField(
                initialValue: _remarks,
                decoration: InputDecoration(
                  labelText: context.tr(
                    widget.task.requiresOutcome
                        ? 'Outcome / remarks'
                        : 'Remarks',
                  ),
                ),
                maxLength: 2000,
                maxLines: 2,
                validator: (value) {
                  final empty = (value ?? '').trim().isEmpty;
                  if (!empty) return null;
                  if (widget.task.requiresOutcome && _status == 'completed') {
                    return context.tr(
                      'Record the follow-up outcome before closing this task.',
                    );
                  }
                  if (_status != 'completed' || _escalate) {
                    return context.tr('Enter remarks for this task.');
                  }
                  return null;
                },
                onSaved: (value) => _remarks = value ?? '',
              ),
              OutlinedButton(
                onPressed: _saving ? null : _pickDueDate,
                child: Text(
                  due == null
                      ? context.tr('Set due date (IST)')
                      : formatIndiaWallTime(context, due),
                ),
              ),
              if (widget.task.canEscalate && _status != 'completed')
                CheckboxListTile(
                  contentPadding: EdgeInsets.zero,
                  title: Text(context.tr('Escalate to manager')),
                  value: _escalate,
                  onChanged: (value) =>
                      setState(() => _escalate = value ?? false),
                ),
            ],
          ),
        ),
      ),
      actions: [
        TextButton(
          onPressed: _saving ? null : () => Navigator.of(context).pop(),
          child: Text(context.tr('Cancel')),
        ),
        FilledButton(
          onPressed: _saving ? null : _save,
          child: Text(_saving ? context.tr('Saving…') : context.tr('Save')),
        ),
      ],
    );
  }
}
